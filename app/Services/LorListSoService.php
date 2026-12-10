<?php

namespace App\Services;

use App\Models\LorSmdSoBatch;
use App\Models\LorSmdSoItem;
use App\Models\User;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class LorListSoService
{
    protected OdooService $odooService;

    public function __construct(OdooService $odooService)
    {
        $this->odooService = $odooService;
    }

    /**
     * Master list of Sales Managers and their labels
     */
    public static function getSalesManagers(): array
    {
        return [
            'Adhit'             => 'Adhit (Semua Tim Adhit)',
            'Bambang S'         => 'Bambang S (Semua Tim Bambang S)',
            'Fuji'              => 'Fuji (Semua Tim Fuji)',
            'Kiki'              => 'Kiki (Semua Tim Kiki)',
            'Sofwan'            => 'Sofwan',
            'Suryanti'          => 'Suryanti (Semua Tim Suryanti)',
            'Wahyu Iskandar'    => 'Wahyu Iskandar (Semua Tim Wahyu Iskandar)',
            'Wahyu Waraka (WW)' => 'Wahyu Waraka / WW (Semua Tim Wahyu W)',
            'Sales'             => 'Sales (General)',
        ];
    }

    /**
     * Sync latest SO movements and confirmations from Odoo for a specific date (default: today).
     * Catches both newly confirmed SOs (date_order) and updated/modified SOs (write_date).
     */
    public function syncFromOdoo(?string $dateFrom = null, ?string $dateTo = null, ?string $salesTeam = null): array
    {
        $todayStr = Carbon::today()->format('Y-m-d');
        $dateFrom = $dateFrom ?: $todayStr;
        $dateTo = $dateTo ?: $todayStr;

        // Convert local Jakarta date to UTC timestamps for Odoo queries
        $fromUtc = Carbon::parse($dateFrom . ' 00:00:00', 'Asia/Jakarta')->setTimezone('UTC')->format('Y-m-d H:i:s');
        $toUtc = Carbon::parse($dateTo . ' 23:59:59', 'Asia/Jakarta')->setTimezone('UTC')->format('Y-m-d H:i:s');

        // Permanently purge any non-rental SOs (e.g. S/... Sold Out)
        LorSmdSoItem::where('so_number', 'not like', 'R/%')->delete();

        // 1. Fetch Chatter Tracking Values for today on sale.order (Status, Return Date, Price, Terminate)
        $chatterTracks = [];
        try {
            $chatterTracks = $this->odooService->execute('mail.tracking.value', 'search_read', [
                [
                    ['mail_message_id.model', '=', 'sale.order'],
                    ['create_date', '>=', $fromUtc],
                    ['create_date', '<=', $toUtc],
                ]
            ], [
                'fields' => ['mail_message_id', 'field_id', 'old_value_char', 'new_value_char', 'old_value_datetime', 'new_value_datetime', 'old_value_float', 'new_value_float', 'create_date']
            ]);
        } catch (\Exception $e) {
            Log::warning('LorListSoService tracking values query failed: ' . $e->getMessage());
        }

        // Map tracking message to SO ID
        $msgIds = [];
        foreach ($chatterTracks as $t) {
            if (!empty($t['mail_message_id'][0])) {
                $msgIds[] = $t['mail_message_id'][0];
            }
        }

        $msgToSoId = [];
        if (!empty($msgIds)) {
            try {
                $msgs = $this->odooService->execute('mail.message', 'read', [array_values(array_unique($msgIds))], ['fields' => ['id', 'res_id']]);
                foreach ($msgs as $m) {
                    $msgToSoId[$m['id']] = $m['res_id'];
                }
            } catch (\Exception $e) {
                Log::warning('LorListSoService message mapping failed: ' . $e->getMessage());
            }
        }

        // Group chatter mutations by SO ID
        $soMutations = [];
        foreach ($chatterTracks as $t) {
            $mid = $t['mail_message_id'][0] ?? null;
            $soId = $msgToSoId[$mid] ?? null;
            if (!$soId) continue;
            $fieldName = is_array($t['field_id']) ? $t['field_id'][1] : $t['field_id'];
            $trackingDtObj = !empty($t['create_date'])
                ? Carbon::parse($t['create_date'], 'UTC')->setTimezone('Asia/Jakarta')
                : null;
            $soMutations[$soId][] = [
                'field'     => $fieldName,
                'old_char'  => $t['old_value_char'] ?? null,
                'new_char'  => $t['new_value_char'] ?? null,
                'old_dt'    => $t['old_value_datetime'] ?? null,
                'new_dt'    => $t['new_value_datetime'] ?? null,
                'old_float' => $t['old_value_float'] ?? null,
                'new_float' => $t['new_value_float'] ?? null,
                'date'      => $trackingDtObj?->format('Y-m-d'),
                'datetime'  => $trackingDtObj?->format('Y-m-d H:i:s'),
                'utc'       => $t['create_date'] ?? null,
            ];
        }

        // 2. Fetch all target SO IDs from Odoo:
        $targetSoIds = [];

        // A. Confirmed in target date range
        try {
            $confirmedIds = $this->odooService->execute('sale.order', 'search', [[
                ['name', 'like', 'R/'],
                ['state', 'in', ['sale', 'done', 'cancel']],
                ['date_order', '>=', $fromUtc],
                ['date_order', '<=', $toUtc],
            ]]);
            $targetSoIds = array_merge($targetSoIds, (array)$confirmedIds);
        } catch (\Exception $e) {
            Log::warning('Search confirmed SOs failed: ' . $e->getMessage());
        }

        // B. Terminated or Force Closed in date range with safeguard against ancient historical terminations
        $terminationCutoff = Carbon::parse($dateFrom)->subDays(31)->format('Y-m-d');
        try {
            $terminatedIds = $this->odooService->execute('sale.order', 'search', [[
                ['name', 'like', 'R/'],
                ['state', 'in', ['sale', 'done', 'cancel']],
                ['write_date', '>=', $fromUtc],
                ['write_date', '<=', $toUtc],
                '|',
                ['is_terminate', '=', true],
                ['is_force_close', '=', true],
                '|',
                ['actual_end_rental', '=', false],
                ['actual_end_rental', '>=', $terminationCutoff . ' 00:00:00'],
            ]]);
            $targetSoIds = array_merge($targetSoIds, (array)$terminatedIds);
        } catch (\Exception $e) {
            Log::warning('Search terminated SOs failed: ' . $e->getMessage());
        }

        // B1. Modified / Updated active SOs in target date range (captures edits to Source Doc, Dates, Customer, etc.)
        try {
            $modifiedIds = $this->odooService->execute('sale.order', 'search', [[
                ['name', 'like', 'R/'],
                ['state', 'in', ['sale', 'done']],
                ['write_date', '>=', $fromUtc],
                ['write_date', '<=', $toUtc],
            ]]);
            $targetSoIds = array_merge($targetSoIds, (array)$modifiedIds);
        } catch (\Exception $e) {
            Log::warning('Search modified active SOs failed: ' . $e->getMessage());
        }

        // B2. Any currently unprinted items in queue (ensures queue items are always refreshed from Odoo on sync)
        try {
            $unprintedSoNumbers = LorSmdSoItem::where('is_printed', false)
                ->where('so_number', 'like', 'R/%')
                ->pluck('so_number')
                ->unique()
                ->values()
                ->all();
            if (!empty($unprintedSoNumbers)) {
                $unprintedOdooIds = $this->odooService->execute('sale.order', 'search', [[
                    ['name', 'in', $unprintedSoNumbers],
                ]]);
                $targetSoIds = array_merge($targetSoIds, (array)$unprintedOdooIds);
            }
        } catch (\Exception $e) {
            Log::warning('Search unprinted SOs from queue failed: ' . $e->getMessage());
        }

        // B3. Also fetch SO IDs where Chatter message mentioning ET/termination OR Rental Start Date change was created in date range
        try {
            $etMessages = $this->odooService->execute('mail.message', 'search_read', [
                [
                    ['model', '=', 'sale.order'],
                    ['date', '>=', $fromUtc],
                    ['date', '<=', $toUtc],
                    '|', '|',
                    ['body', 'ilike', 'ET'],
                    ['body', 'ilike', 'terminate'],
                    ['body', 'ilike', 'Rental Start Date'],
                ]
            ], [
                'fields' => ['id', 'res_id', 'date', 'body']
            ]);
            foreach ($etMessages as $em) {
                if (!empty($em['res_id'])) {
                    $targetSoIds[] = $em['res_id'];
                }
            }
        } catch (\Exception $e) {
            Log::warning('Search ET messages failed: ' . $e->getMessage());
        }

        // C. Chatter mutations SO IDs (Return Date extensions, Untaxed Amount price updates, Customer switches)
        $targetSoIds = array_merge($targetSoIds, array_keys($soMutations));
        $targetSoIds = array_values(array_unique(array_filter($targetSoIds)));

        if (empty($targetSoIds)) {
            return ['synced' => 0, 'new' => 0, 'updated' => 0];
        }

        // Safe fields confirmed to exist on sale.order (NOTE: duration_days & remaining_hours must NOT be batch-read due to Odoo singleton compute)
        $fields = [
            'id', 'name', 'state', 'client_order_ref', 'partner_id', 'date_order',
            'user_id', 'team_id', 'rental_type', 'duration_uom_type', 'rental_status',
            'actual_start_rental', 'actual_end_rental', 'rental_start_date',
            'rental_return_date', 'initial_end_date', 'is_terminate', 'is_force_close', 'is_extended', 'is_tender',
            'is_switch_customer', 'order_line', 'amount_total', 'origin', 'write_date',
            'previous_so_id', 'previous_customer_id'
        ];

        try {
            $orders = [];
            foreach (array_chunk($targetSoIds, 200) as $chunkIds) {
                $chunkOrders = $this->odooService->execute('sale.order', 'read', [$chunkIds], [
                    'fields' => $fields,
                ]);
                $orders = array_merge($orders, (array)$chunkOrders);
            }
        } catch (\Exception $e) {
            Log::error('LorListSoService sync read failed: ' . $e->getMessage());
            throw new \Exception('Failed to read SOs from Odoo: ' . $e->getMessage());
        }

        if (empty($orders)) {
            return ['synced' => 0, 'new' => 0, 'updated' => 0];
        }

        // Collect partner IDs for city lookup
        $partnerIds = [];
        $allLineIds = [];
        foreach ($orders as $order) {
            if (!empty($order['partner_id']) && is_array($order['partner_id'])) {
                $partnerIds[] = $order['partner_id'][0];
            }
            if (!empty($order['order_line'])) {
                $allLineIds = array_merge($allLineIds, (array)$order['order_line']);
            }
        }

        // Fetch partner cities in batch
        $partnerCities = [];
        if (!empty($partnerIds)) {
            try {
                $partners = $this->odooService->execute('res.partner', 'read', [
                    array_values(array_unique($partnerIds)),
                    ['id', 'city']
                ]);
                foreach ($partners as $p) {
                    $partnerCities[$p['id']] = $p['city'] ?? null;
                }
            } catch (\Exception $e) {
                Log::warning('LorListSoService partner city fetch failed: ' . $e->getMessage());
            }
        }

        // Fetch lines in chunks of 300
        $linesById = [];
        $lotIds = [];
        $lineChunks = array_chunk(array_unique($allLineIds), 300);
        $lineFields = [
            'id', 'order_id', 'product_id', 'name', 'reserved_lot_ids', 'pickedup_lot_ids',
            'duration_price', 'price_unit', 'price_subtotal', 'is_original'
        ];

        foreach ($lineChunks as $chunk) {
            try {
                $fetchedLines = $this->odooService->execute('sale.order.line', 'read', [$chunk], [
                    'fields' => $lineFields,
                ]);
                foreach ($fetchedLines as $l) {
                    $linesById[$l['id']] = $l;
                    foreach (['reserved_lot_ids', 'pickedup_lot_ids'] as $lf) {
                        if (!empty($l[$lf]) && is_array($l[$lf])) {
                            foreach ($l[$lf] as $lid) {
                                $lotIds[] = $lid;
                            }
                        }
                    }
                }
            } catch (\Exception $e) {
                Log::warning('LorListSoService lines fetch failed for chunk: ' . $e->getMessage());
            }
        }

        // Batch resolve lot names (police number / unit code) and vehicle_year from stock.lot
        $lotNames = [];
        $lotYears = [];
        if (!empty($lotIds)) {
            try {
                $lotChunks = array_chunk(array_values(array_unique($lotIds)), 300);
                foreach ($lotChunks as $lChunk) {
                    $lots = $this->odooService->execute('stock.lot', 'read', [$lChunk, ['id', 'name', 'vehicle_year']]);
                    foreach ($lots as $lot) {
                        $lotNames[$lot['id']] = $lot['name'] ?? null;
                        $lotYears[$lot['id']] = $lot['vehicle_year'] ?? null;
                    }
                }
            } catch (\Exception $e) {
                Log::warning('LorListSoService lot names fetch failed: ' . $e->getMessage());
            }
        }

        // Batch resolve dispatched move lines to detect RBO
        $allSoNames = array_filter(array_column($orders, 'name'));
        $dispatchedLotsBySo = [];
        if (!empty($allSoNames)) {
            try {
                $soChunks = array_chunk($allSoNames, 100);
                foreach ($soChunks as $soChunk) {
                    $moveLines = $this->odooService->execute('stock.move.line', 'search_read', [
                        [
                            ['origin', 'in', $soChunk],
                            ['state', 'in', ['assigned', 'done']],
                            ['location_dest_id.complete_name', 'ilike', 'Rental'],
                        ]
                    ], [
                        'fields' => ['origin', 'lot_id', 'date', 'state'],
                        'order'  => 'date asc, id asc',
                    ]);
                    foreach ($moveLines as $ml) {
                        $orig = $ml['origin'];
                        if (!empty($ml['lot_id'])) {
                            if (!isset($dispatchedLotsBySo[$orig])) {
                                $dispatchedLotsBySo[$orig] = [];
                            }
                            $dispatchedLotsBySo[$orig][] = [
                                'lot_id'   => is_array($ml['lot_id']) ? $ml['lot_id'][0] : $ml['lot_id'],
                                'lot_name' => is_array($ml['lot_id']) ? $ml['lot_id'][1] : $ml['lot_id'],
                                'state'    => $ml['state'] ?? '',
                            ];
                        }
                    }
                }
            } catch (\Exception $e) {
                Log::warning('LorListSoService RBO move lines query failed: ' . $e->getMessage());
            }
        }

        // Batch resolve Chatter messages (mail.message) to accurately detect ET/Amandemen memo dates
        // AND extract the latest Sales Admin (SA) manual Log Note for Terminate & Force Close items.
        $etMsgMap = [];
        $etMsgDatetimeMap = [];
        $saLogNoteMap = [];
        $bodyStartChangeMap = [];
        $targetSoIdsAll = array_filter(array_column($orders, 'id'));
        if (!empty($targetSoIdsAll)) {
            $saPartnerIds = [5335]; // Fallback: SA Officer shared account partner ID
            $saAuthorNames = ['sa officer'];
            try {
                $saUsers = $this->odooService->execute('res.users', 'search_read', [[
                    '|',
                    ['login', '=', 'mkt.salesadmin@hartonorentcar.com'],
                    ['name', 'ilike', 'SA Officer'],
                ]], ['fields' => ['id', 'name', 'partner_id']]);
                foreach ($saUsers as $u) {
                    if (!empty($u['partner_id'][0])) {
                        $saPartnerIds[] = (int)$u['partner_id'][0];
                    }
                    if (!empty($u['partner_id'][1])) {
                        $saAuthorNames[] = mb_strtolower(trim((string)$u['partner_id'][1]));
                    }
                }

                $saEmployees = $this->odooService->execute('hr.employee', 'search_read', [[
                    ['department_id.name', 'ilike', 'Sales Admin'],
                ]], ['fields' => ['name', 'work_contact_id']]);
                foreach ($saEmployees as $emp) {
                    if (!empty($emp['name'])) {
                        $saAuthorNames[] = mb_strtolower(trim((string)$emp['name']));
                    }
                    if (!empty($emp['work_contact_id'][0])) {
                        $saPartnerIds[] = (int)$emp['work_contact_id'][0];
                    }
                    if (!empty($emp['work_contact_id'][1])) {
                        $saAuthorNames[] = mb_strtolower(trim((string)$emp['work_contact_id'][1]));
                    }
                }
            } catch (\Exception $e) {
                Log::warning('Resolve SA author list failed: ' . $e->getMessage());
            }
            $saPartnerIds = array_values(array_unique($saPartnerIds));
            $saAuthorNames = array_values(array_unique($saAuthorNames));

            try {
                $soIdChunks = array_chunk($targetSoIdsAll, 100);
                foreach ($soIdChunks as $sChunk) {
                    $allEtMsgs = $this->odooService->execute('mail.message', 'search_read', [
                        [
                            ['res_id', 'in', $sChunk],
                            ['model', '=', 'sale.order'],
                            ['message_type', 'in', ['comment', 'notification']],
                        ]
                    ], [
                        'fields' => ['res_id', 'date', 'message_type', 'subtype_id', 'author_id', 'body'],
                        'order'  => 'date desc',
                    ]);
                    foreach ($allEtMsgs as $em) {
                        $soId = $em['res_id'];
                        $rawHtml = (string)($em['body'] ?? '');
                        $rawSpaced = preg_replace('/<\/(?:p|div|li|tr)>|<br\s*\/?>/i', ' ', $rawHtml);
                        $clean = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($rawSpaced), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

                        if (!isset($etMsgMap[$soId])) {
                            $isInvoiceNotif = (($em['message_type'] ?? '') === 'notification' && stripos($clean, 'Invoice') !== false)
                                || preg_match('/^Invoice\s+[A-Z0-9\/-]+\s+paid/i', $clean);
                            if (!$isInvoiceNotif && preg_match('/(?:\bET\b|\bterminate\b|\bCL\b|tgl\.?\s*tarik|amandemen|kerusakan|accident|stop\s+sewa)/i', $clean)) {
                                $etDt = Carbon::parse($em['date'], 'UTC')->setTimezone('Asia/Jakarta');
                                $etMsgMap[$soId] = $etDt->format('Y-m-d');
                                $etMsgDatetimeMap[$soId] = $etDt->format('Y-m-d H:i:s');
                            }
                        }

                        // Detect Hartono Odoo notification-body Rental Start Date changes (when tracking=0 on sub-module/wizard writes)
                        if (($em['message_type'] ?? '') === 'notification'
                            && !empty($em['date'])
                            && $em['date'] >= $fromUtc
                            && $em['date'] <= $toUtc
                            && preg_match('/(\d{2}\/\d{2}\/\d{4})\s+\d{2}:\d{2}:\d{2}\s*(?:→|->)\s*(\d{2}\/\d{2}\/\d{4})\s+\d{2}:\d{2}:\d{2}\s*\(Rental Start Date\)/iu', $clean, $sdMatch)) {
                            $oldStartNorm = Carbon::createFromFormat('d/m/Y', $sdMatch[1])->format('Y-m-d');
                            $newStartNorm = Carbon::createFromFormat('d/m/Y', $sdMatch[2])->format('Y-m-d');
                            if ($oldStartNorm !== $newStartNorm && !isset($bodyStartChangeMap[$soId])) {
                                $msgDt = Carbon::parse($em['date'], 'UTC')->setTimezone('Asia/Jakarta');
                                $bodyStartChangeMap[$soId] = [
                                    'old_start' => $oldStartNorm,
                                    'new_start' => $newStartNorm,
                                    'date'      => $msgDt->format('Y-m-d'),
                                    'datetime'  => $msgDt->format('Y-m-d H:i:s'),
                                    'utc'       => $em['date'],
                                ];
                            }
                        }

                        if (!isset($saLogNoteMap[$soId]) && ($em['message_type'] ?? '') === 'comment' && $clean !== '') {
                            $subtypeId = is_array($em['subtype_id'] ?? null) ? (int)($em['subtype_id'][0] ?? 0) : 0;
                            $subtypeName = is_array($em['subtype_id'] ?? null) ? strtolower(trim((string)($em['subtype_id'][1] ?? ''))) : '';
                            $isNoteSubtype = ($subtypeId === 2) || ($subtypeName === 'note') || ($subtypeId === 0 && $subtypeName === '');

                            $authorPid = is_array($em['author_id'] ?? null) ? (int)($em['author_id'][0] ?? 0) : 0;
                            $authorName = is_array($em['author_id'] ?? null) ? trim((string)($em['author_id'][1] ?? '')) : '';
                            $authorNameLower = mb_strtolower($authorName);

                            $isSaAuthor = in_array($authorPid, $saPartnerIds, true)
                                || ($authorNameLower !== '' && in_array($authorNameLower, $saAuthorNames, true))
                                || str_contains($authorNameLower, 'sa officer');

                            if ($isNoteSubtype && $isSaAuthor) {
                                $noteDt = Carbon::parse($em['date'], 'UTC')->setTimezone('Asia/Jakarta');
                                $saLogNoteMap[$soId] = [
                                    'body'   => $clean,
                                    'author' => $authorName !== '' ? $authorName : 'SA Officer',
                                    'date'   => $noteDt->format('d/m/Y H:i'),
                                ];
                            }
                        }
                    }
                }
            } catch (\Exception $e) {
                Log::warning('Batch ET message read failed: ' . $e->getMessage());
            }
        }

        $newCount = 0;
        $updatedCount = 0;

        // Preload latest saved local item per SO (zero extra per-order queries) so we can detect REGULER UoM flips (hourly <-> daily)
        $latestLocalBySo = [];
        if (!empty($allSoNames)) {
            $existingRows = LorSmdSoItem::whereIn('so_number', array_values(array_unique($allSoNames)))
                ->orderByDesc('id')
                ->get(['id', 'so_number', 'rental_type', 'duration_months', 'raw_odoo_data']);
            foreach ($existingRows as $exRow) {
                if (!isset($latestLocalBySo[$exRow->so_number])) {
                    $latestLocalBySo[$exRow->so_number] = $exRow;
                }
            }
        }
        $outgoingDoneDatesCache = [];

        foreach ($orders as $order) {
            $soName = $order['name'] ?? null;
            if (!$soName) continue;

            // Strictly exclude non-rental SOs (e.g. S/... - Sold Out / unit sales)
            if (!str_starts_with($soName, 'R/')) {
                continue;
            }
            if (($order['rental_type'] ?? '') === 'none') {
                continue;
            }

            // Strictly exclude Quotations (draft or sent state) - only confirmed or cancelled SOs belong in List SO
            $soState = $order['state'] ?? '';
            if (in_array($soState, ['draft', 'sent'])) {
                // Self-cleaning: Automatically purge from unprinted queue if it was mistakenly saved
                LorSmdSoItem::where('so_number', $soName)
                    ->where('is_printed', false)
                    ->delete();
                continue;
            }

            $teamName = is_array($order['team_id'] ?? null) ? $order['team_id'][1] : null;
            $salesperson = is_array($order['user_id'] ?? null) ? $order['user_id'][1] : null;
            $customerName = is_array($order['partner_id'] ?? null) ? $order['partner_id'][1] : null;
            $partnerId = is_array($order['partner_id'] ?? null) ? $order['partner_id'][0] : null;
            $customerCode = $order['client_order_ref'] ?? null;
            $area = $partnerId ? ($partnerCities[$partnerId] ?? null) : null;
            $rType = strtoupper((string)($order['rental_type'] ?? 'SUBSCRIPTION'));
            if (in_array($rType, ['REGULER', 'REGULAR'])) {
                $rentalType = 'REGULER';
            } else {
                $rentalType = 'SUBSCRIPTION';
            }

            // Find main vehicle line
            $orderLines = [];
            if (!empty($order['order_line'])) {
                foreach ((array)$order['order_line'] as $lid) {
                    if (isset($linesById[$lid])) {
                        $orderLines[] = $linesById[$lid];
                    }
                }
            }

            // Filter for vehicle line (exclude CADANGAN BIAYA or fee-only lines if vehicle exists)
            $mainLine = null;
            foreach ($orderLines as $l) {
                $pName = is_array($l['product_id'] ?? null) ? $l['product_id'][1] : '';
                if (stripos($pName, 'CADANGAN BIAYA') === false && stripos($pName, 'BIAYA ADMIN') === false) {
                    $mainLine = $l;
                    break;
                }
            }
            if (!$mainLine && !empty($orderLines)) {
                $mainLine = $orderLines[0];
            }

            // Extract vehicle details
            $productName = is_array($mainLine['product_id'] ?? null) ? $mainLine['product_id'][1] : null;
            $reservedLot = null;
            $vehicleYear = null;
            if (!empty($mainLine['reserved_lot_ids']) && is_array($mainLine['reserved_lot_ids'])) {
                $firstLotId = $mainLine['reserved_lot_ids'][0];
                $reservedLot = $lotNames[$firstLotId] ?? $firstLotId;
                $vehicleYear = $lotYears[$firstLotId] ?? null;
            } elseif (!empty($mainLine['pickedup_lot_ids']) && is_array($mainLine['pickedup_lot_ids'])) {
                $firstLotId = $mainLine['pickedup_lot_ids'][0];
                $reservedLot = $lotNames[$firstLotId] ?? $firstLotId;
                $vehicleYear = $lotYears[$firstLotId] ?? null;
            }

            $durationPrice = (float)($mainLine['duration_price'] ?? $mainLine['price_unit'] ?? 0);
            $totalPrice = (float)($order['amount_total'] ?? $mainLine['price_subtotal'] ?? 0);
            
            // RBO Detection: Check if unit dispatched differs from contracted reserved lot, or is_original is false
            $rbo = '-';
            $isOriginal = $mainLine['is_original'] ?? true;
            $reservedLotId = !empty($mainLine['reserved_lot_ids'][0]) ? $mainLine['reserved_lot_ids'][0] : null;

            if (!empty($dispatchedLotsBySo[$soName])) {
                $rboCandidate = null;
                foreach ($dispatchedLotsBySo[$soName] as $dispatched) {
                    if (($reservedLotId && $dispatched['lot_id'] != $reservedLotId) || !$isOriginal) {
                        $rboCandidate = $dispatched['lot_name'];
                        break;
                    }
                }
                if ($rboCandidate) {
                    $rbo = $rboCandidate;
                }
            } elseif (!$isOriginal) {
                if (!empty($mainLine['pickedup_lot_ids'][0])) {
                    $pickedLotId = $mainLine['pickedup_lot_ids'][0];
                    if ($pickedLotId != $reservedLotId) {
                        $rbo = $lotNames[$pickedLotId] ?? (string)$pickedLotId;
                    }
                }
            }

            // Order Date & Source Document
            $orderDate = !empty($order['date_order']) ? $this->parseOdooDate($order['date_order']) : null;
            $sourceDoc = !empty($order['origin']) ? $order['origin'] : ($order['client_order_ref'] ?? null);
            $prevSoFromOdoo = is_array($order['previous_so_id'] ?? null) ? ($order['previous_so_id'][1] ?? null) : null;
            $prevSoIdFromOdoo = is_array($order['previous_so_id'] ?? null) ? ($order['previous_so_id'][0] ?? null) : null;
            $prevCustFromOdoo = is_array($order['previous_customer_id'] ?? null) ? ($order['previous_customer_id'][1] ?? null) : null;

            // Effective Start Date (Converted from UTC to Asia/Jakarta)
            $startDate = !empty($order['actual_start_rental']) 
                ? $this->parseOdooDate($order['actual_start_rental']) 
                : (!empty($order['rental_start_date']) ? $this->parseOdooDate($order['rental_start_date']) : null);

            // Effective End Date (Converted from UTC to Asia/Jakarta)
            $endDate = !empty($order['rental_return_date']) 
                ? $this->parseOdooDate($order['rental_return_date']) 
                : (!empty($order['initial_end_date']) ? $this->parseOdooDate($order['initial_end_date']) : null);

            $actualEnd = !empty($order['actual_end_rental']) ? $this->parseOdooDate($order['actual_end_rental']) : null;

            // Duration in months (Subscription) or hours/days (Reguler)
            $durationMonths = null;
            if ($rentalType === 'REGULER') {
                if ($startDate && $endDate) {
                    try {
                        $startDt = Carbon::parse($order['actual_start_rental'] ?? $order['rental_start_date'] ?? $startDate);
                        $endDt = Carbon::parse($order['actual_end_rental'] ?? $order['rental_return_date'] ?? $endDate);
                        $diffHours = (int) $startDt->diffInHours($endDt);
                        $days = (int) floor($diffHours / 24);
                        $remHours = $diffHours % 24;
                        if ($days > 0 && $remHours > 0) {
                            $durationMonths = "{$days} hari {$remHours} jam";
                        } elseif ($days > 0) {
                            $durationMonths = "{$days} hari";
                        } elseif ($remHours > 0) {
                            $durationMonths = "{$remHours} jam";
                        } else {
                            $durationMonths = "1 hari";
                        }
                    } catch (\Exception $e) {
                        $durationMonths = '-';
                    }
                }
            } else {
                if ($startDate && $endDate) {
                    try {
                        $sCarbon = Carbon::parse($startDate);
                        $eCarbon = Carbon::parse($endDate)->addDay();
                        $diff = $sCarbon->diff($eCarbon);
                        $m = $diff->y * 12 + $diff->m;
                        $d = $diff->d;
                        if ($d >= 28) {
                            $m++;
                            $d = 0;
                        }
                        $durationMonths = ($d > 0) ? "{$m} MONTHS {$d} DAYS" : "{$m} MONTHS";
                    } catch (\Exception $e) {
                        $durationMonths = null;
                    }
                }
            }

            // Inspect Chatter mutations for this specific SO
            $soId = $order['id'];
            $mutations = $soMutations[$soId] ?? [];
            $chatterExtend = null;
            $chatterStartChange = $bodyStartChangeMap[$soId] ?? null;
            $chatterPrice = null;
            $chatterTerminate = false;
            $chatterConfirmed = false;
            $chatterCustomerSwitch = null;

            foreach ($mutations as $m) {
                $mDt = $m['datetime'] ?? null;
                // Customer mutation (Switch Customer in same SO)
                if (stripos($m['field'], 'Customer') !== false && !empty($m['old_char']) && !empty($m['new_char'])) {
                    if (!$chatterCustomerSwitch || ($mDt && $mDt >= ($chatterCustomerSwitch['datetime'] ?? ''))) {
                        $chatterCustomerSwitch = [
                            'old_customer' => $m['old_char'],
                            'new_customer' => $m['new_char'],
                            'date'         => $m['date'],
                            'datetime'     => $mDt,
                        ];
                    }
                }

                // Rental Start Date change (used for REVISI on already-running SOs)
                if (stripos($m['field'], 'Rental Start Date') !== false
                    && !empty($m['old_dt'])
                    && !empty($m['new_dt'])
                    && $m['old_dt'] !== $m['new_dt']) {
                    if (!$chatterStartChange || ($mDt && $mDt >= ($chatterStartChange['datetime'] ?? ''))) {
                        $chatterStartChange = [
                            'old_start'     => $this->parseOdooDate($m['old_dt']),
                            'new_start'     => $this->parseOdooDate($m['new_dt']),
                            'old_start_utc' => $m['old_dt'],
                            'date'          => $m['date'],
                            'datetime'      => $mDt,
                            'utc'           => $m['utc'] ?? null,
                        ];
                    }
                }

                // Return date extend
                if ((stripos($m['field'], 'Rental Return Date') !== false || stripos($m['field'], 'Return Date') !== false) && !empty($m['new_dt'])) {
                    if (!$chatterExtend || ($mDt && $mDt >= ($chatterExtend['datetime'] ?? ''))) {
                        $chatterExtend = [
                            'old_end'  => !empty($m['old_dt']) ? $this->parseOdooDate($m['old_dt']) : null,
                            'new_end'  => $this->parseOdooDate($m['new_dt']),
                            'date'     => $m['date'],
                            'datetime' => $mDt,
                        ];
                    }
                }

                // Untaxed Amount tracking (Capture earliest old_untaxed -> latest new_untaxed across same-window edits)
                if (stripos($m['field'], 'Untaxed Amount') !== false && !empty($m['old_float']) && !empty($m['new_float'])) {
                    if (!$chatterPrice) {
                        $chatterPrice = [
                            'old_untaxed'    => (float)$m['old_float'],
                            'new_untaxed'    => (float)$m['new_float'],
                            'date'           => $m['date'],
                            'first_datetime' => $mDt,
                            'datetime'       => $mDt,
                        ];
                    } else {
                        if ($mDt && (!($chatterPrice['first_datetime'] ?? null) || $mDt < $chatterPrice['first_datetime'])) {
                            $chatterPrice['old_untaxed'] = (float)$m['old_float'];
                            $chatterPrice['first_datetime'] = $mDt;
                        }
                        if ($mDt && (!($chatterPrice['datetime'] ?? null) || $mDt >= $chatterPrice['datetime'])) {
                            $chatterPrice['new_untaxed'] = (float)$m['new_float'];
                            $chatterPrice['date'] = $m['date'];
                            $chatterPrice['datetime'] = $mDt;
                        }
                    }
                }

                // Termination / Cancel
                if (stripos($m['field'], 'is_terminate') !== false || ($m['new_char'] === 'Cancelled' || $m['new_char'] === 'cancel')) {
                    if (!$chatterTerminate || ($mDt && $mDt >= ($chatterTerminate['datetime'] ?? ''))) {
                        $chatterTerminate = [
                            'date'     => $m['date'],
                            'datetime' => $mDt,
                        ];
                    }
                }
                // Status confirmation
                if ((stripos($m['field'], 'Status') !== false || stripos($m['field'], 'state') !== false) 
                    && in_array(strtolower((string)$m['new_char']), ['sales order', 'sale', 'done', 'reserved'])) {
                    if (!$chatterConfirmed || ($mDt && $mDt >= ($chatterConfirmed['datetime'] ?? ''))) {
                        $chatterConfirmed = [
                            'date'     => $m['date'],
                            'datetime' => $mDt,
                        ];
                    }
                }
            }

            $isConfirmedInRange = !empty($chatterConfirmed) || (!empty($order['date_order']) && $order['date_order'] >= $fromUtc && $order['date_order'] <= $toUtc);
            $isWriteDateInRange = !empty($order['write_date']) && $order['write_date'] >= $fromUtc && $order['write_date'] <= $toUtc;
            $isActualEndInRange = !empty($order['actual_end_rental']) && $order['actual_end_rental'] >= $fromUtc && $order['actual_end_rental'] <= $toUtc;

            $isTerminateFlag = !empty($order['is_terminate']);
            $isForceCloseFlag = !empty($order['is_force_close']);
            $isExtendedFlag = !empty($order['is_extended']);
            $isSwitchCustomerFlag = !empty($order['is_switch_customer']);

            $odooDateOrderDt = !empty($order['date_order'])
                ? Carbon::parse($order['date_order'], 'UTC')->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s')
                : null;
            $odooWriteDt = !empty($order['write_date'])
                ? Carbon::parse($order['write_date'], 'UTC')->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s')
                : null;
            $updateDate = $odooWriteDt ? substr($odooWriteDt, 0, 10) : $orderDate;

            // Collect all matching events for target date independently
            $eventsToSave = [];

            // 1. SWITCH CUSTOMER:
            // Case A: Customer chatter mutation occurred on target date (Edit on same SO)
            $emittedSwitchCustomer = false;
            if (!empty($chatterCustomerSwitch)) {
                $emittedSwitchCustomer = true;
                $prevEndDateCust = null;
                if ($prevSoIdFromOdoo) {
                    $prevInfo = $this->findPreviousSwitchedOrder($order, $reservedLotId, $prevSoIdFromOdoo);
                    $prevEndDateCust = $prevInfo['previous_end_date_cust'] ?? null;
                }
                $eventsToSave[] = [
                    'transaction_type'       => 'SWITCH_CUSTOMER',
                    'order_date'             => $chatterCustomerSwitch['date'] ?? $updateDate,
                    'event_datetime'         => $chatterCustomerSwitch['datetime'] ?? $odooWriteDt,
                    'start_date'             => $startDate,
                    'end_date'               => $endDate,
                    'previous_end_date'      => null,
                    'duration_price'         => $durationPrice,
                    'previous_duration_price'=> null,
                    'actual_end_rental_date' => null,
                    'previous_so'            => $prevSoFromOdoo,
                    'previous_customer'      => $chatterCustomerSwitch['old_customer'],
                    'previous_end_date_cust' => $prevEndDateCust,
                    'rbo'                    => $rbo,
                ];
            } elseif ($isConfirmedInRange && ($isSwitchCustomerFlag || (!empty($prevCustFromOdoo) && $prevCustFromOdoo !== $customerName))) {
                // Case B/C: Newly confirmed SO that is a Switch Customer (explicit previous_customer_id OR Odoo is_switch_customer flag)
                $emittedSwitchCustomer = true;
                $prevInfo = $this->findPreviousSwitchedOrder($order, $reservedLotId, $prevSoIdFromOdoo);
                $eventsToSave[] = [
                    'transaction_type'       => 'SWITCH_CUSTOMER',
                    'order_date'             => (is_array($chatterConfirmed) ? $chatterConfirmed['date'] : null) ?? $orderDate,
                    'event_datetime'         => (is_array($chatterConfirmed) ? ($chatterConfirmed['datetime'] ?? null) : null) ?? $odooDateOrderDt,
                    'start_date'             => $startDate,
                    'end_date'               => $endDate,
                    'previous_end_date'      => null,
                    'duration_price'         => $durationPrice,
                    'previous_duration_price'=> null,
                    'actual_end_rental_date' => null,
                    'previous_so'            => $prevSoFromOdoo ?? ($prevInfo['previous_so'] ?? null),
                    'previous_customer'      => $prevCustFromOdoo ?? ($prevInfo['previous_customer'] ?? null),
                    'previous_end_date_cust' => $prevInfo['previous_end_date_cust'] ?? null,
                    'rbo'                    => $rbo,
                ];
            }

            // 2. TERMINATE & FORCE CLOSE:
            // Must currently be terminated, force closed, or in cancelled state in Odoo
            $isCurrentlyTerminated = $isTerminateFlag || $isForceCloseFlag || (($order['state'] ?? '') === 'cancel');
            if (!$isCurrentlyTerminated) {
                // If SO is currently active, ensure no stale/false unprinted termination record remains
                LorSmdSoItem::where('so_number', $soName)
                    ->whereIn('transaction_type', ['TERMINATE', 'FORCE_CLOSE'])
                    ->where('is_printed', false)
                    ->delete();
            }
            $etMsgDate = $etMsgMap[$order['id']] ?? null;
            $isEtMsgInRange = $etMsgDate !== null && $etMsgDate >= $dateFrom && $etMsgDate <= $dateTo;
            $isActualEndRecent = empty($actualEnd) || ($actualEnd >= $terminationCutoff);

            // Safeguard: block historical terminated SOs from re-entering TERMINATE merely because
            // Odoo write_date changed on unrelated fields without any recent termination signal.
            $hasValidTerminationSignal = $isActualEndInRange
                || !empty($chatterTerminate)
                || $isEtMsgInRange
                || ($isWriteDateInRange && $isActualEndRecent);

            if ($isCurrentlyTerminated && $hasValidTerminationSignal) {
                $termDate = $etMsgDate
                    ?? (is_array($chatterTerminate) ? $chatterTerminate['date'] : null)
                    ?? ($isActualEndInRange ? $actualEnd : $updateDate);
                $termDatetime = $etMsgDatetimeMap[$order['id']]
                    ?? (is_array($chatterTerminate) ? ($chatterTerminate['datetime'] ?? null) : null)
                    ?? $odooWriteDt;

                // Ensure the termination event actually occurred within the selected date range
                if ($termDate >= $dateFrom && $termDate <= $dateTo) {
                    $transType = $isForceCloseFlag ? 'FORCE_CLOSE' : 'TERMINATE';
                    $eventsToSave[] = [
                        'transaction_type'       => $transType,
                        'order_date'             => $termDate,
                        'event_datetime'         => $termDatetime,
                        'start_date'             => $startDate,
                        'end_date'               => $endDate,
                        'previous_end_date'      => null,
                        'duration_price'         => $durationPrice,
                        'previous_duration_price'=> null,
                        'actual_end_rental_date' => $actualEnd ?: $this->parseOdooDate($order['write_date']),
                        'previous_so'            => $prevSoFromOdoo,
                        'previous_customer'      => null,
                        'previous_end_date_cust' => null,
                        'rbo'                    => $rbo,
                        'vehicle_year'           => $vehicleYear,
                    ];
                }
            } elseif ($isCurrentlyTerminated && !empty($actualEnd) && $actualEnd < $terminationCutoff && !$isEtMsgInRange && empty($chatterTerminate)) {
                // Self-clean any stale/misclassified unprinted TERMINATE/FORCE_CLOSE row where both
                // actual_end_rental AND the latest ET chatter memo are >31 days older than that item's order_date.
                $staleTerms = LorSmdSoItem::where('so_number', $soName)
                    ->whereIn('transaction_type', ['TERMINATE', 'FORCE_CLOSE'])
                    ->where('is_printed', false)
                    ->get();
                foreach ($staleTerms as $st) {
                    $itemOrderDateStr = $st->order_date?->format('Y-m-d');
                    if (!$itemOrderDateStr) {
                        continue;
                    }
                    $itemCutoff = Carbon::parse($itemOrderDateStr)->subDays(31)->format('Y-m-d');
                    $isItemActualAncient = $actualEnd < $itemCutoff;
                    $isItemEtAncient = $etMsgDate === null || $etMsgDate < $itemCutoff;
                    if ($isItemActualAncient && $isItemEtAncient) {
                        $st->delete();
                    }
                }
            }

            // 2.5 REVISI (Running / Already Picked-Up SOs with Start Sewa change or ST Hourly <-> Daily flip):
            $currentUomType = strtolower(trim((string) ($order['duration_uom_type'] ?? '')));
            $prevSavedItem = $latestLocalBySo[$soName] ?? null;
            $prevUomType = $this->inferSavedDurationUom($prevSavedItem);
            $hasUomFlip = ($rentalType === 'REGULER')
                && $prevUomType !== null
                && in_array($currentUomType, ['hourly', 'daily'], true)
                && $prevUomType !== $currentUomType
                && $isWriteDateInRange;

            $emittedRevisi = false;
            $revisiReason = null;
            $revisiDate = null;
            $revisiDatetime = null;

            if (!$emittedSwitchCustomer && !$isCurrentlyTerminated) {
                $startRevisedRunning = !empty($chatterStartChange)
                    && $this->hasOrderPickedUpBeforeMutation($order, $chatterStartChange['utc'] ?? null, $outgoingDoneDatesCache);
                $uomFlippedRunning = $hasUomFlip
                    && $this->hasOrderPickedUpBeforeMutation($order, null, $outgoingDoneDatesCache);

                if ($startRevisedRunning || $uomFlippedRunning) {
                    $reasons = [];
                    if ($startRevisedRunning) {
                        $reasons[] = sprintf('Start Sewa %s -> %s', $chatterStartChange['old_start'] ?? '-', $chatterStartChange['new_start'] ?? '-');
                    }
                    if ($uomFlippedRunning) {
                        $reasons[] = sprintf('ST %s -> %s', ucfirst($prevUomType), ucfirst($currentUomType));
                    }
                    $revisiReason = implode(' | ', $reasons);
                    $revisiDate = ($startRevisedRunning ? ($chatterStartChange['date'] ?? null) : null)
                        ?? ($chatterExtend['date'] ?? $chatterPrice['date'] ?? $updateDate);
                    $revisiDatetime = ($startRevisedRunning ? ($chatterStartChange['datetime'] ?? null) : null)
                        ?? ($chatterExtend['datetime'] ?? $chatterPrice['datetime'] ?? $odooWriteDt);

                    // Prevent duplicate/stale entries in RESERVED / EXTEND / UPDATE_PRICE on this revision
                    LorSmdSoItem::where('so_number', $soName)
                        ->whereIn('transaction_type', ['RESERVED', 'EXTEND', 'UPDATE_PRICE', 'EXTEND_UPDATE_PRICE'])
                        ->where('is_printed', false)
                        ->delete();

                    $emittedRevisi = true;
                    $eventsToSave[] = [
                        'transaction_type'        => 'REVISI',
                        'order_date'              => $revisiDate,
                        'event_datetime'          => $revisiDatetime,
                        'start_date'              => $startDate,
                        'end_date'                => $endDate,
                        'previous_end_date'       => null,
                        'duration_price'          => $durationPrice,
                        'previous_duration_price' => null,
                        'actual_end_rental_date'  => null,
                        'previous_so'             => $prevSoFromOdoo,
                        'previous_customer'       => null,
                        'previous_end_date_cust'  => null,
                        'rbo'                     => $rbo,
                        'vehicle_year'            => $vehicleYear,
                        'revisi_reason'           => $revisiReason,
                    ];
                }
            }

            // 3. EXTEND & UPDATE PRICE:
            $hasExtendEvent = !$emittedRevisi && !empty($chatterExtend);
            $hasUntaxedChangeEvent = !$emittedRevisi && !empty($chatterPrice) && ($chatterPrice['old_untaxed'] != $chatterPrice['new_untaxed']);

            if ($hasExtendEvent && $hasUntaxedChangeEvent) {
                $oldUntaxed = (float) $chatterPrice['old_untaxed'];
                $newUntaxed = (float) $chatterPrice['new_untaxed'];
                $isRateUnchanged = false;

                // Case 1: Both old & new Odoo subtotals are clean billing-month multiples of the current duration_price
                // (e.g. migrated Rentcar->Odoo contracts like 19 -> 20 Odoo months on a 36-month contract).
                if ($durationPrice > 0) {
                    $oldBillingUnits = $oldUntaxed / $durationPrice;
                    $newBillingUnits = $newUntaxed / $durationPrice;
                    if (
                        $oldBillingUnits >= 0.9
                        && $newBillingUnits >= 0.9
                        && abs($oldBillingUnits - round($oldBillingUnits)) <= 0.02
                        && abs($newBillingUnits - round($newBillingUnits)) <= 0.02
                    ) {
                        $isRateUnchanged = true;
                    }
                }

                // Case 2: Compute rate per Odoo-billed month (offsetting any pre-Odoo migrated months so
                // genuine rate changes on migrated contracts still calculate the true previous monthly rate).
                $sCarbon = Carbon::parse($startDate);
                $oldECarbon = Carbon::parse($chatterExtend['old_end'] ?? $this->parseOdooDate($order['initial_end_date']) ?? $endDate)->addDay();
                $newECarbon = Carbon::parse($chatterExtend['new_end'] ?? $endDate)->addDay();
                $oldM = max(1, (int) round($sCarbon->diffInMonths($oldECarbon)));
                $newM = max(1, (int) round($sCarbon->diffInMonths($newECarbon)));

                $missingPreOdooMonths = 0.0;
                if ($rentalType === 'SUBSCRIPTION' && $durationPrice > 0 && $newM > 1) {
                    $odooUnitsNew = $newUntaxed / $durationPrice;
                    if ($odooUnitsNew >= 0.9 && $odooUnitsNew < ($newM - 0.5)) {
                        $missingPreOdooMonths = max(0.0, $newM - $odooUnitsNew);
                    }
                }

                $effOldM = max(1.0, $oldM - $missingPreOdooMonths);
                $effNewM = max(1.0, $newM - $missingPreOdooMonths);

                $calcOldRate = round($oldUntaxed / $effOldM);
                $calcNewRate = round($newUntaxed / $effNewM);

                // Also check against prorate fractional months if contract length changed non-integers at constant rate
                if (!$isRateUnchanged && $durationPrice > 0) {
                    $oldFloatM = max(0.25, (float) $sCarbon->floatDiffInMonths($oldECarbon) - $missingPreOdooMonths);
                    $prorateOldRate = round($oldUntaxed / $oldFloatM);
                    if (abs($prorateOldRate - $durationPrice) <= ($durationPrice * 0.01)) {
                        $isRateUnchanged = true;
                    }
                }

                // If monthly rates differ by more than 1%, it is EXTEND & UPDATE PRICE
                if (!$isRateUnchanged && abs($calcOldRate - $calcNewRate) > ($calcNewRate * 0.01)) {
                    LorSmdSoItem::where('so_number', $soName)
                        ->where('transaction_type', 'EXTEND')
                        ->where('is_printed', false)
                        ->delete();
                    $eventsToSave[] = [
                        'transaction_type'       => 'EXTEND_UPDATE_PRICE',
                        'order_date'             => $chatterExtend['date'] ?? $chatterPrice['date'] ?? $updateDate,
                        'event_datetime'         => $chatterExtend['datetime'] ?? $chatterPrice['datetime'] ?? $odooWriteDt,
                        'start_date'             => $startDate,
                        'end_date'               => $chatterExtend['new_end'] ?? $endDate,
                        'previous_end_date'      => $chatterExtend['old_end'] ?? $this->parseOdooDate($order['initial_end_date']) ?? null,
                        'duration_price'         => $durationPrice,
                        'previous_duration_price'=> $calcOldRate,
                        'actual_end_rental_date' => null,
                        'previous_so'            => $prevSoFromOdoo,
                        'previous_customer'      => null,
                        'previous_end_date_cust' => null,
                        'rbo'                    => $rbo,
                        'vehicle_year'           => $vehicleYear,
                    ];
                } else {
                    // EXTEND ONLY (Monthly rate stayed constant, like SO 846 or migrated contracts)
                    LorSmdSoItem::where('so_number', $soName)
                        ->where('transaction_type', 'EXTEND_UPDATE_PRICE')
                        ->where('is_printed', false)
                        ->delete();
                    $eventsToSave[] = [
                        'transaction_type'       => 'EXTEND',
                        'order_date'             => $chatterExtend['date'] ?? $updateDate,
                        'event_datetime'         => $chatterExtend['datetime'] ?? $odooWriteDt,
                        'start_date'             => $startDate,
                        'end_date'               => $chatterExtend['new_end'] ?? $endDate,
                        'previous_end_date'      => $chatterExtend['old_end'] ?? $this->parseOdooDate($order['initial_end_date']) ?? null,
                        'duration_price'         => $durationPrice,
                        'previous_duration_price'=> null, // Unchanged!
                        'actual_end_rental_date' => null,
                        'previous_so'            => $prevSoFromOdoo,
                        'previous_customer'      => null,
                        'previous_end_date_cust' => null,
                        'rbo'                    => $rbo,
                        'vehicle_year'           => $vehicleYear,
                    ];
                }
            } elseif ($hasExtendEvent && !$hasUntaxedChangeEvent) {
                // EXTEND ONLY
                $eventsToSave[] = [
                    'transaction_type'       => 'EXTEND',
                    'order_date'             => $chatterExtend['date'] ?? $updateDate,
                    'event_datetime'         => $chatterExtend['datetime'] ?? $odooWriteDt,
                    'start_date'             => $startDate,
                    'end_date'               => $chatterExtend['new_end'] ?? $endDate,
                    'previous_end_date'      => $chatterExtend['old_end'] ?? $this->parseOdooDate($order['initial_end_date']) ?? null,
                    'duration_price'         => $durationPrice,
                    'previous_duration_price'=> null,
                    'actual_end_rental_date' => null,
                    'previous_so'            => $prevSoFromOdoo,
                    'previous_customer'      => null,
                    'previous_end_date_cust' => null,
                    'rbo'                    => $rbo,
                    'vehicle_year'           => $vehicleYear,
                ];
            } elseif (!$hasExtendEvent && $hasUntaxedChangeEvent) {
                // UPDATE PRICE ONLY (Return date did not change, but untaxed amount changed!)
                $calcOldPrice = ($chatterPrice['new_untaxed'] > 0)
                    ? round($durationPrice * ($chatterPrice['old_untaxed'] / $chatterPrice['new_untaxed']))
                    : null;

                $eventsToSave[] = [
                    'transaction_type'       => 'UPDATE_PRICE',
                    'order_date'             => $chatterPrice['date'] ?? $updateDate,
                    'event_datetime'         => $chatterPrice['datetime'] ?? $odooWriteDt,
                    'start_date'             => $startDate,
                    'end_date'               => $endDate,
                    'previous_end_date'      => null,
                    'duration_price'         => $durationPrice,
                    'previous_duration_price'=> $calcOldPrice,
                    'actual_end_rental_date' => null,
                    'previous_so'            => $prevSoFromOdoo,
                    'previous_customer'      => null,
                    'previous_end_date_cust' => null,
                    'rbo'                    => $rbo,
                ];
            }

            // 4. RESERVED (Subscription or Reguler):
            if ($isConfirmedInRange && !$isTerminateFlag && !$isForceCloseFlag && !$emittedSwitchCustomer && !$emittedRevisi) {
                $eventsToSave[] = [
                    'transaction_type'       => 'RESERVED',
                    'order_date'             => (is_array($chatterConfirmed) ? $chatterConfirmed['date'] : null) ?? $orderDate,
                    'event_datetime'         => (is_array($chatterConfirmed) ? ($chatterConfirmed['datetime'] ?? null) : null) ?? $odooDateOrderDt,
                    'start_date'             => $startDate,
                    'end_date'               => $endDate,
                    'previous_end_date'      => null,
                    'duration_price'         => $durationPrice,
                    'previous_duration_price'=> null,
                    'actual_end_rental_date' => null,
                    'previous_so'            => $prevSoFromOdoo,
                    'previous_customer'      => null,
                    'previous_end_date_cust' => null,
                    'rbo'                    => $rbo,
                ];
            } elseif ($emittedSwitchCustomer) {
                // Move out of RESERVED if this newly confirmed SO belongs in Switch Customer
                LorSmdSoItem::where('so_number', $soName)
                    ->where('transaction_type', 'RESERVED')
                    ->where('is_printed', false)
                    ->delete();
            }

            $saLogNote = $saLogNoteMap[$order['id']] ?? null;
            $resolvedConfirmDuration = null;

            foreach ($eventsToSave as $event) {
                $transType = $event['transaction_type'];
                $isTermType = $transType === 'TERMINATE';
                $eventDuration = ($rentalType === 'REGULER' && $transType === 'RESERVED')
                    ? ($resolvedConfirmDuration ??= $this->resolveConfirmRegulerDuration($order, $durationMonths))
                    : $durationMonths;

                // Check for an unprinted record first; otherwise compare against the latest printed record
                $existingQuery = LorSmdSoItem::where('so_number', $soName)
                                            ->where('transaction_type', $transType);

                $unprinted = (clone $existingQuery)->where('is_printed', false)->latest('id')->first();

                if ($unprinted) {
                    $rawExtra = [
                        'vehicle_year'      => $event['vehicle_year'] ?? $vehicleYear,
                        'duration_uom_type' => $currentUomType ?: null,
                    ];
                    if (!empty($event['revisi_reason'])) {
                        $rawExtra['revisi_reason'] = $event['revisi_reason'];
                    }
                    if ($isTermType) {
                        $rawExtra['sa_log_note'] = $saLogNote['body'] ?? null;
                        $rawExtra['sa_log_note_author'] = $saLogNote['author'] ?? null;
                        $rawExtra['sa_log_note_date'] = $saLogNote['date'] ?? null;
                    }
                    $unprinted->update([
                        'rental_type'            => $rentalType,
                        'transaction_type'       => $transType,
                        'sales_team'             => $teamName,
                        'salesperson'            => $salesperson,
                        'customer_code'          => $customerCode,
                        'customer_name'          => $customerName,
                        'duration_months'        => $eventDuration,
                        'order_date'             => $event['order_date'] ?? $orderDate,
                        'start_date'             => $event['start_date'],
                        'end_date'               => $event['end_date'],
                        'previous_end_date'      => $event['previous_end_date'] ?? $unprinted->previous_end_date,
                        'actual_end_rental_date' => $event['actual_end_rental_date'] ?? $unprinted->actual_end_rental_date,
                        'product'                => $productName,
                        'reserved_lot'           => $reservedLot,
                        'duration_price'         => $event['duration_price'],
                        'previous_duration_price'=> $event['previous_duration_price'],
                        'total_price'            => $totalPrice,
                        'previous_so'            => $event['previous_so'] ?? $prevSoFromOdoo ?? $unprinted->previous_so,
                        'previous_customer'      => $event['previous_customer'] ?? $prevCustFromOdoo ?? $unprinted->previous_customer,
                        'previous_end_date_cust' => $event['previous_end_date_cust'] ?? $unprinted->previous_end_date_cust,
                        'area'                   => $area,
                        'rbo'                    => ($rbo !== '-') ? $rbo : $unprinted->rbo,
                        'source_doc'             => $sourceDoc,
                        'raw_odoo_data'          => array_merge($unprinted->raw_odoo_data ?? [], $rawExtra),
                    ]);
                    $updatedCount++;
                    continue;
                }

                $printed = (clone $existingQuery)->with('batch')->where('is_printed', true)->latest('id')->first();
                if ($printed && !$this->shouldRequeuePrintedItem($printed, $event, $odooWriteDt, $reservedLot, $rbo)) {
                    // Already printed with no newer confirmation or core mutation
                    continue;
                }

                $rawCreate = [
                    'vehicle_year'      => $event['vehicle_year'] ?? $vehicleYear,
                    'duration_uom_type' => $currentUomType ?: null,
                ];
                if (!empty($event['revisi_reason'])) {
                    $rawCreate['revisi_reason'] = $event['revisi_reason'];
                }
                if ($isTermType) {
                    $rawCreate['sa_log_note'] = $saLogNote['body'] ?? null;
                    $rawCreate['sa_log_note_author'] = $saLogNote['author'] ?? null;
                    $rawCreate['sa_log_note_date'] = $saLogNote['date'] ?? null;
                }

                // Create a distinct new unprinted row (first time or post-print re-confirmation/update)
                LorSmdSoItem::create([
                        'so_number'              => $soName,
                        'rental_type'            => $rentalType,
                        'transaction_type'       => $transType,
                        'sales_team'             => $teamName,
                        'salesperson'            => $salesperson,
                        'customer_code'          => $customerCode,
                        'customer_name'          => $customerName,
                        'duration_months'        => $eventDuration,
                        'order_date'             => $event['order_date'] ?? $orderDate,
                        'start_date'             => $event['start_date'],
                        'end_date'               => $event['end_date'],
                        'previous_end_date'      => $event['previous_end_date'],
                        'actual_end_rental_date' => $event['actual_end_rental_date'],
                        'product'                => $productName,
                        'reserved_lot'           => $reservedLot,
                        'rbo'                    => $event['rbo'] ?? $rbo,
                        'previous_so'            => $event['previous_so'] ?? $prevSoFromOdoo,
                        'previous_customer'      => $event['previous_customer'] ?? $prevCustFromOdoo,
                        'previous_end_date_cust' => $event['previous_end_date_cust'],
                        'area'                   => $area,
                        'duration_price'         => $event['duration_price'],
                        'previous_duration_price'=> $event['previous_duration_price'],
                        'total_price'            => $totalPrice,
                        'komisi'                 => 0,
                        'opsi_beli'              => '-',
                        'tags'                   => $salesperson,
                        'source_doc'             => $sourceDoc,
                        'is_printed'             => false,
                    'raw_odoo_data'          => $rawCreate,
                ]);
                $newCount++;
            }

            // If no new/distinct mutation event occurred in date range, but this SO already has UNPRINTED item(s) in the queue:
            // Refresh the unprinted item(s) with the latest fields from Odoo (Source Document, Customer, Lot, Price, etc.)
            if (empty($eventsToSave)) {
                $unprintedItems = LorSmdSoItem::where('so_number', $soName)
                    ->where('is_printed', false)
                    ->get();

                foreach ($unprintedItems as $unprintedItem) {
                    $rawRefresh = [
                        'vehicle_year'      => $vehicleYear,
                        'odoo_write_date'   => $order['write_date'] ?? null,
                        'duration_uom_type' => $currentUomType ?: null,
                    ];
                    if ($unprintedItem->transaction_type === 'TERMINATE') {
                        $rawRefresh['sa_log_note'] = $saLogNote['body'] ?? null;
                        $rawRefresh['sa_log_note_author'] = $saLogNote['author'] ?? null;
                        $rawRefresh['sa_log_note_date'] = $saLogNote['date'] ?? null;
                    }
                    $itemDuration = ($rentalType === 'REGULER' && $unprintedItem->transaction_type === 'RESERVED')
                        ? ($resolvedConfirmDuration ??= $this->resolveConfirmRegulerDuration($order, $durationMonths))
                        : $durationMonths;
                    $unprintedItem->update([
                        'rental_type'     => $rentalType,
                        'sales_team'      => $teamName ?: $unprintedItem->sales_team,
                        'salesperson'     => $salesperson ?: $unprintedItem->salesperson,
                        'customer_code'   => $customerCode,
                        'customer_name'   => $customerName ?: $unprintedItem->customer_name,
                        'area'            => $area ?: $unprintedItem->area,
                        'source_doc'      => $sourceDoc,
                        'product'         => $productName ?: $unprintedItem->product,
                        'reserved_lot'    => $reservedLot ?: $unprintedItem->reserved_lot,
                        'rbo'             => ($rbo !== '-') ? $rbo : $unprintedItem->rbo,
                        'duration_price'  => $durationPrice ?: $unprintedItem->duration_price,
                        'total_price'     => $totalPrice ?: $unprintedItem->total_price,
                        'duration_months' => $itemDuration ?: $unprintedItem->duration_months,
                        'start_date'      => $startDate ?: $unprintedItem->start_date,
                        'end_date'        => $endDate ?: $unprintedItem->end_date,
                        'raw_odoo_data'   => array_merge($unprintedItem->raw_odoo_data ?? [], $rawRefresh),
                    ]);
                    $updatedCount++;
                }
            }
        }

        return [
            'synced'  => count($orders),
            'new'     => $newCount,
            'updated' => $updatedCount,
        ];
    }

    /**
     * Get unprinted items grouped by the 6 Excel transaction categories.
     * Supports filtering by Sales Manager (which includes all teams under that manager).
     */
    public function getUnprintedGrouped(?string $salesManager = null, ?User $user = null): array
    {
        $query = LorSmdSoItem::unprinted();

        if (!empty($salesManager) && $salesManager !== 'all') {
            if ($salesManager === 'Wahyu Waraka (WW)' || $salesManager === 'WW' || stripos($salesManager, 'Wahyu W') !== false) {
                $query->where(function($q) {
                    $q->where('sales_team', 'like', 'Wahyu W%')->orWhere('sales_team', 'WW');
                });
            } elseif ($salesManager === 'Sofwan') {
                $query->where('sales_team', 'like', '%Sofwan%');
            } elseif ($salesManager === 'Wahyu Iskandar') {
                $query->where('sales_team', 'like', '%Wahyu Iskandar%');
            } elseif ($salesManager === 'Sales') {
                $query->where('sales_team', 'like', 'Sales%');
            } else {
                $query->where('sales_team', 'like', $salesManager . '%');
            }
        }

        // Apply User Scope if not admin
        if ($user && !$user->isItAdmin()) {
            $allowedTeams = $user->getAllowedSalesTeams();
            $allowedPersons = $user->getAllowedSalespersons();
            if (!empty($allowedTeams) && !empty($allowedPersons)) {
                $query->whereIn('sales_team', $allowedTeams)->whereIn('salesperson', $allowedPersons);
            } elseif (!empty($allowedTeams)) {
                $query->whereIn('sales_team', $allowedTeams);
            } elseif (!empty($allowedPersons)) {
                $query->whereIn('salesperson', $allowedPersons);
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        $items = $query->orderBy('start_date', 'asc')->get();

        return $this->formatGroupedItems($items);
    }

    /**
     * Unified helper to group items into categories, including subcategories for Terminate & Extend.
     */
    public function formatGroupedItems($items, array $extra = []): array
    {
        $base = [
            'reserved_subscription'     => $items->where('transaction_type', 'RESERVED')->where('rental_type', 'SUBSCRIPTION')->values(),
            'reserved_reguler'          => $items->where('transaction_type', 'RESERVED')->where('rental_type', 'REGULER')->values(),
            'terminate_and_force_close' => $items->whereIn('transaction_type', ['TERMINATE', 'FORCE_CLOSE'])->values(),
            'terminate'                 => $items->where('transaction_type', 'TERMINATE')->values(),
            'force_close'               => $items->where('transaction_type', 'FORCE_CLOSE')->values(),
            'extend_and_update_price'   => $items->whereIn('transaction_type', ['EXTEND', 'UPDATE_PRICE', 'EXTEND_UPDATE_PRICE'])->values(),
            'extend_only'               => $items->where('transaction_type', 'EXTEND')->values(),
            'update_price_only'         => $items->where('transaction_type', 'UPDATE_PRICE')->values(),
            'extend_and_update_both'    => $items->where('transaction_type', 'EXTEND_UPDATE_PRICE')->values(),
            'extend'                    => $items->where('transaction_type', 'EXTEND')->values(),
            'update_price'              => $items->where('transaction_type', 'UPDATE_PRICE')->values(),
            'switch_customer'           => $items->where('transaction_type', 'SWITCH_CUSTOMER')->values(),
            'revisi'                    => $items->where('transaction_type', 'REVISI')->values(),
            'total_count'               => $items->count(),
            'all_items'                 => $items,
        ];

        return array_merge($base, $extra);
    }

    /**
     * Generate PDF Preview string without creating a batch or updating is_printed status.
     * Optionally filtered by specific selected item IDs.
     */
    public function generatePreviewPdf(?string $salesManager = null, ?User $user = null, ?array $itemIds = null): string
    {
        $query = LorSmdSoItem::unprinted();

        if (!empty($itemIds)) {
            $query->whereIn('id', $itemIds);
        }

        if (!empty($salesManager) && $salesManager !== 'all') {
            if ($salesManager === 'Wahyu Waraka (WW)' || $salesManager === 'WW' || stripos($salesManager, 'Wahyu W') !== false) {
                $query->where(function($q) {
                    $q->where('sales_team', 'like', 'Wahyu W%')->orWhere('sales_team', 'WW');
                });
            } elseif ($salesManager === 'Sofwan') {
                $query->where('sales_team', 'like', '%Sofwan%');
            } elseif ($salesManager === 'Wahyu Iskandar') {
                $query->where('sales_team', 'like', '%Wahyu Iskandar%');
            } elseif ($salesManager === 'Sales') {
                $query->where('sales_team', 'like', 'Sales%');
            } else {
                $query->where('sales_team', 'like', $salesManager . '%');
            }
        }

        if ($user && !$user->isItAdmin()) {
            $allowedTeams = $user->getAllowedSalesTeams();
            $allowedPersons = $user->getAllowedSalespersons();
            if (!empty($allowedTeams) && !empty($allowedPersons)) {
                $query->whereIn('sales_team', $allowedTeams)->whereIn('salesperson', $allowedPersons);
            } elseif (!empty($allowedTeams)) {
                $query->whereIn('sales_team', $allowedTeams);
            } elseif (!empty($allowedPersons)) {
                $query->whereIn('salesperson', $allowedPersons);
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        $items = $query->orderBy('start_date', 'asc')->get();
        $teamName = $salesManager && $salesManager !== 'all' ? $salesManager : 'ALL TEAMS';

        $batch = (object)[
            'batch_no'        => 'DRAFT-PREVIEW',
            'printed_by_name' => $user ? $user->name : 'System Preview',
            'printed_at'      => Carbon::now(),
            'total_so'        => $items->count(),
            'print_count'     => 1,
        ];

        $viewData = $this->formatGroupedItems($items, [
            'batch'           => $batch,
            'sales_team'      => $teamName,
            'printed_at'      => Carbon::now()->format('d/m/Y H:i'),
            'duplicate_count' => 0,
            'is_duplicate'    => false,
        ]);

        $options = new Options();
        $options->set('isRemoteEnabled', true);
        $options->set('defaultFont', 'Helvetica');
        $dompdf = new Dompdf($options);

        $html = view('lor.list_so.pdf', $viewData)->render();
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();

        return $dompdf->output();
    }

    /**
     * Generate HTML Preview string without PDF encoding, perfectly immune to browser toolbars.
     */
    public function generatePreviewHtml(?string $salesManager = null, ?User $user = null, ?array $itemIds = null): string
    {
        $query = LorSmdSoItem::unprinted();

        if (!empty($itemIds)) {
            $query->whereIn('id', $itemIds);
        }

        if (!empty($salesManager) && $salesManager !== 'all') {
            if ($salesManager === 'Wahyu Waraka (WW)' || $salesManager === 'WW' || stripos($salesManager, 'Wahyu W') !== false) {
                $query->where(function($q) {
                    $q->where('sales_team', 'like', 'Wahyu W%')->orWhere('sales_team', 'WW');
                });
            } elseif ($salesManager === 'Sofwan') {
                $query->where('sales_team', 'like', '%Sofwan%');
            } elseif ($salesManager === 'Wahyu Iskandar') {
                $query->where('sales_team', 'like', '%Wahyu Iskandar%');
            } elseif ($salesManager === 'Sales') {
                $query->where('sales_team', 'like', 'Sales%');
            } else {
                $query->where('sales_team', 'like', $salesManager . '%');
            }
        }

        if ($user && !$user->isItAdmin()) {
            $allowedTeams = $user->getAllowedSalesTeams();
            $allowedPersons = $user->getAllowedSalespersons();
            if (!empty($allowedTeams) && !empty($allowedPersons)) {
                $query->whereIn('sales_team', $allowedTeams)->whereIn('salesperson', $allowedPersons);
            } elseif (!empty($allowedTeams)) {
                $query->whereIn('sales_team', $allowedTeams);
            } elseif (!empty($allowedPersons)) {
                $query->whereIn('salesperson', $allowedPersons);
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        $items = $query->orderBy('start_date', 'asc')->get();
        $teamName = $salesManager && $salesManager !== 'all' ? $salesManager : 'ALL TEAMS';

        $batch = (object)[
            'batch_no'        => 'DRAFT-PREVIEW',
            'printed_by_name' => $user ? $user->name : 'System Preview',
            'printed_at'      => Carbon::now(),
            'total_so'        => $items->count(),
            'print_count'     => 1,
        ];

        $viewData = $this->formatGroupedItems($items, [
            'batch'           => $batch,
            'sales_team'      => $teamName,
            'printed_at'      => Carbon::now()->format('d/m/Y H:i'),
            'duplicate_count' => 0,
            'is_duplicate'    => false,
        ]);

        return view('lor.list_so.pdf', $viewData)->render();
    }

    /**
     * Generate HTML preview for an existing printed batch from history.
     */
    public function generateBatchPreviewHtml(int $batchId): string
    {
        $batch = LorSmdSoBatch::with('items')->findOrFail($batchId);
        $items = $batch->items()->orderBy('start_date', 'asc')->get();

        $viewData = $this->formatGroupedItems($items, [
            'batch'           => $batch,
            'sales_team'      => $batch->sales_team ?? 'ALL TEAMS',
            'printed_at'      => Carbon::parse($batch->printed_at)->format('d/m/Y H:i'),
            'duplicate_count' => ($batch->print_count ?? 1) > 1 ? ($batch->print_count - 1) : 0,
            'is_duplicate'    => ($batch->print_count ?? 1) > 1,
        ]);

        return view('lor.list_so.pdf', $viewData)->render();
    }

    /**
     * Generate PDF and mark all selected items as PRINTED in a new Batch.
     */
    public function createPrintBatch(array $itemIds, User $user, ?string $salesTeam = null): array
    {
        $items = LorSmdSoItem::whereIn('id', $itemIds)->where('is_printed', false)->get();
        if ($items->isEmpty()) {
            throw new \Exception('Tidak ada antrean SO terpilih untuk dicetak.');
        }

        $todayStr = Carbon::now()->format('Ymd');
        $batchCountToday = LorSmdSoBatch::whereDate('printed_at', Carbon::today())->count() + 1;
        $batchNo = sprintf('SO-BATCH-%s-%03d', $todayStr, $batchCountToday);

        $teamName = $salesTeam && $salesTeam !== 'all' ? $salesTeam : 'ALL TEAMS';

        // 1. Create Batch (Initial Original Print -> print_count = 1)
        $batch = LorSmdSoBatch::create([
            'batch_no'        => $batchNo,
            'sales_team'      => $teamName,
            'printed_by_id'   => $user->id,
            'printed_by_name' => $user->name,
            'printed_at'      => Carbon::now(),
            'total_so'        => $items->count(),
            'print_count'     => 1,
        ]);

        // 2. Mark items as printed
        LorSmdSoItem::whereIn('id', $items->pluck('id'))->update([
            'is_printed' => true,
            'batch_id'   => $batch->id,
        ]);

        // 3. Group for PDF template
        $grouped = $this->formatGroupedItems($items, [
            'batch'           => $batch,
            'sales_team'      => $teamName,
            'printed_at'      => Carbon::now()->format('d/m/Y H:i'),
            'duplicate_count' => 0,
            'is_duplicate'    => false,
        ]);

        // 4. Render PDF with Dompdf
        $options = new Options();
        $options->set('isRemoteEnabled', true);
        $options->set('defaultFont', 'Helvetica');
        $dompdf = new Dompdf($options);

        $html = view('lor.list_so.pdf', $grouped)->render();
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();

        $pdfOutput = $dompdf->output();

        // 5. Save PDF in storage
        $filename = sprintf('list_so_batches/%s.pdf', $batchNo);
        Storage::disk('public')->put($filename, $pdfOutput);

        $batch->update(['pdf_path' => $filename]);

        return [
            'batch'      => $batch,
            'pdf_output' => $pdfOutput,
            'filename'   => sprintf('%s.pdf', $batchNo),
        ];
    }

    /**
     * Reprint past batch PDF with DUPLIKAT increment stamp.
     */
    public function reprintBatchPdf(int $batchId, User $user): array
    {
        $batch = LorSmdSoBatch::with('items')->findOrFail($batchId);
        $items = $batch->items()->orderBy('start_date', 'asc')->get();

        if (($batch->print_count ?? 1) <= 0) {
            $duplicateCount = 0;
            $isDuplicate = false;
            $batch->print_count = 1;
            $batch->save();
        } else {
            // Increment print count
            $duplicateCount = $batch->print_count; // e.g. print_count 1 -> next reprint is DUPLIKAT 1
            $batch->print_count = $batch->print_count + 1;
            $batch->save();
            $isDuplicate = true;
        }

        $grouped = $this->formatGroupedItems($items, [
            'batch'           => $batch,
            'sales_team'      => $batch->sales_team ?? 'ALL TEAMS',
            'printed_at'      => Carbon::parse($batch->printed_at)->format('d/m/Y H:i'),
            'duplicate_count' => $duplicateCount,
            'is_duplicate'    => $isDuplicate,
        ]);

        $options = new Options();
        $options->set('isRemoteEnabled', true);
        $options->set('defaultFont', 'Helvetica');
        $dompdf = new Dompdf($options);

        $html = view('lor.list_so.pdf', $grouped)->render();
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();

        $pdfOutput = $dompdf->output();

        return [
            'batch'           => $batch,
            'pdf_output'      => $pdfOutput,
            'filename'        => $duplicateCount > 0 ? sprintf('%s_DUPLIKAT_%d.pdf', $batch->batch_no, $duplicateCount) : sprintf('%s.pdf', $batch->batch_no),
            'duplicate_count' => $duplicateCount,
        ];
    }

    /**
     * Determine whether an already-printed SO event should re-enter the unprinted queue
     * because a newer confirmation/mutation or core contract change happened after printing.
     */
    protected function shouldRequeuePrintedItem(
        LorSmdSoItem $printed,
        array $event,
        ?string $odooWriteDt,
        ?string $reservedLot,
        string $rbo
    ): bool {
        $printedAt = $printed->batch?->printed_at ?? $printed->updated_at;
        if (!$printedAt) {
            return false;
        }

        $eventDt = $event['event_datetime'] ?? null;
        if ($eventDt && Carbon::parse($eventDt)->gt($printedAt)) {
            return true;
        }

        if (!$odooWriteDt || Carbon::parse($odooWriteDt)->lte($printedAt)) {
            return false;
        }

        $newOrderDate = $event['order_date'] ?? null;
        $oldOrderDate = $printed->order_date?->format('Y-m-d');
        if ($newOrderDate && $newOrderDate !== $oldOrderDate) {
            return true;
        }

        $newStart = $event['start_date'] ?? null;
        $oldStart = $printed->start_date?->format('Y-m-d');
        if ($newStart && $newStart !== $oldStart) {
            return true;
        }

        $newEnd = $event['end_date'] ?? null;
        $oldEnd = $printed->end_date?->format('Y-m-d');
        if ($newEnd && $newEnd !== $oldEnd) {
            return true;
        }

        $newLot = trim((string)($reservedLot ?? ''));
        $oldLot = trim((string)($printed->reserved_lot ?? ''));
        if ($newLot !== '' && $newLot !== $oldLot) {
            return true;
        }

        $newRbo = trim((string)($event['rbo'] ?? $rbo));
        $oldRbo = trim((string)($printed->rbo ?: '-'));
        if ($newRbo !== $oldRbo) {
            return true;
        }

        if (abs((float)($event['duration_price'] ?? 0) - (float)($printed->duration_price ?? 0)) > 0.01) {
            return true;
        }

        $newActualEnd = $event['actual_end_rental_date'] ?? null;
        $oldActualEnd = $printed->actual_end_rental_date?->format('Y-m-d');
        if ($newActualEnd && $newActualEnd !== $oldActualEnd) {
            return true;
        }

        return false;
    }

    /**
     * Resolve the superseded SO, previous customer, and previous customer end date
     * for a Two-SO Switch Customer flow using explicit previous_so_id or shared reserved/picked-up lot.
     */
    protected function findPreviousSwitchedOrder(array $order, ?int $reservedLotId, ?int $prevSoIdFromOdoo): ?array
    {
        try {
            $orderFields = [
                'id', 'name', 'partner_id', 'state',
                'actual_start_rental', 'actual_end_rental',
                'rental_start_date', 'rental_return_date',
                'is_switch_customer', 'date_order',
            ];

            if ($prevSoIdFromOdoo) {
                $direct = $this->odooService->execute('sale.order', 'read', [[$prevSoIdFromOdoo], $orderFields]);
                if (!empty($direct[0])) {
                    $prev = $direct[0];
                    $endRaw = $prev['actual_end_rental'] ?: ($prev['rental_return_date'] ?? null);
                    return [
                        'previous_so'            => $prev['name'] ?? null,
                        'previous_customer'      => is_array($prev['partner_id'] ?? null) ? ($prev['partner_id'][1] ?? null) : null,
                        'previous_end_date_cust' => $this->parseOdooDate($endRaw),
                    ];
                }
            }

            if (!$reservedLotId) {
                return null;
            }

            $lines = $this->odooService->execute('sale.order.line', 'search_read', [
                [
                    ['order_id', '!=', $order['id']],
                    '|',
                    ['reserved_lot_ids', 'in', [$reservedLotId]],
                    ['pickedup_lot_ids', 'in', [$reservedLotId]],
                ]
            ], ['fields' => ['order_id']]);

            $candIds = [];
            foreach ($lines as $l) {
                if (!empty($l['order_id'][0])) {
                    $candIds[] = (int)$l['order_id'][0];
                }
            }
            $candIds = array_values(array_unique($candIds));
            if (empty($candIds)) {
                return null;
            }

            $candidates = $this->odooService->execute('sale.order', 'read', [$candIds, $orderFields]);
            $currPartnerId = is_array($order['partner_id'] ?? null) ? ($order['partner_id'][0] ?? null) : null;
            $currStart = $this->parseOdooDate($order['actual_start_rental'] ?: ($order['rental_start_date'] ?? null));

            $scored = [];
            foreach ($candidates as $cand) {
                if (!in_array($cand['state'] ?? '', ['sale', 'done'])) {
                    continue;
                }
                $candStart = $this->parseOdooDate($cand['actual_start_rental'] ?: ($cand['rental_start_date'] ?? null));
                $isEarlier = ($candStart && $currStart && $candStart < $currStart) || (($cand['id'] ?? 0) < ($order['id'] ?? 0));
                if (!$isEarlier) {
                    continue;
                }

                $score = 0;
                if (!empty($cand['is_switch_customer'])) {
                    $score += 10;
                }
                $candPartnerId = is_array($cand['partner_id'] ?? null) ? ($cand['partner_id'][0] ?? null) : null;
                if ($candPartnerId && $currPartnerId && $candPartnerId !== $currPartnerId) {
                    $score += 5;
                }

                $endRaw = $cand['actual_end_rental'] ?: ($cand['rental_return_date'] ?? null);
                $endYmd = $this->parseOdooDate($endRaw) ?? '0000-00-00';

                $scored[] = [
                    'score' => $score,
                    'end'   => $endYmd,
                    'id'    => (int)($cand['id'] ?? 0),
                    'order' => $cand,
                ];
            }

            if (empty($scored)) {
                return null;
            }

            usort($scored, function ($a, $b) {
                return ($b['score'] <=> $a['score'])
                    ?: strcmp($b['end'], $a['end'])
                    ?: ($b['id'] <=> $a['id']);
            });

            $best = $scored[0]['order'];
            $endRaw = $best['actual_end_rental'] ?: ($best['rental_return_date'] ?? null);

            return [
                'previous_so'            => $best['name'] ?? null,
                'previous_customer'      => is_array($best['partner_id'] ?? null) ? ($best['partner_id'][1] ?? null) : null,
                'previous_end_date_cust' => $this->parseOdooDate($endRaw),
            ];
        } catch (\Exception $e) {
            Log::warning('findPreviousSwitchedOrder failed for ' . ($order['name'] ?? '') . ': ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Resolve SO CONFIRM REGULER duration from Odoo's Duration fields (duration_days, remaining_hours, duration_uom_type)
     * rather than subtracting rental_start -> rental_return hours.
     * Note: duration_days / remaining_hours MUST be read 1 record at a time because Odoo's hrc_invoice._compute_duration()
     * throws ValueError on multi-record reads.
     */
    protected function resolveConfirmRegulerDuration(array $order, ?string $fallback): ?string
    {
        $orderId = $order['id'] ?? null;
        if (empty($orderId)) {
            return $fallback;
        }

        try {
            $res = $this->odooService->execute('sale.order', 'read', [[(int) $orderId], ['duration_days', 'remaining_hours', 'duration_uom_type']]);
            $rec = is_array($res) && !empty($res[0]) ? $res[0] : null;
            if (!$rec) {
                return $fallback;
            }

            $days = (int) ($rec['duration_days'] ?? 0);
            $remHours = (int) ($rec['remaining_hours'] ?? 0);
            $uom = strtolower((string) ($rec['duration_uom_type'] ?? ($order['duration_uom_type'] ?? '')));

            if ($uom === 'hourly' && $days === 0 && $remHours > 0) {
                return "{$remHours} jam";
            }
            if ($days > 0 && $remHours > 0) {
                return "{$days} hari {$remHours} jam";
            }
            if ($days > 0) {
                return "{$days} hari";
            }
            if ($remHours > 0) {
                return "{$remHours} jam";
            }
        } catch (\Exception $e) {
            Log::warning('resolveConfirmRegulerDuration failed for ' . ($order['name'] ?? $orderId) . ': ' . $e->getMessage());
        }

        return $fallback;
    }

    /**
     * Infer previously saved REGULER UoM ('hourly' or 'daily') from raw_odoo_data or duration label.
     */
    protected function inferSavedDurationUom(?LorSmdSoItem $prevItem): ?string
    {
        if (!$prevItem) {
            return null;
        }

        $saved = strtolower(trim((string) ($prevItem->raw_odoo_data['duration_uom_type'] ?? '')));
        if (in_array($saved, ['hourly', 'daily'], true)) {
            return $saved;
        }

        if ($prevItem->rental_type === 'REGULER' && !empty($prevItem->duration_months)) {
            $dm = strtolower((string) $prevItem->duration_months);
            if (str_contains($dm, 'hari')) {
                return 'daily';
            }
            if (str_contains($dm, 'jam')) {
                return 'hourly';
            }
        }

        return null;
    }

    /**
     * Check whether an SO was already picked up ("sudah berjalan") at/before a mutation UTC timestamp.
     * Queries Odoo stock.picking ONLY when a candidate REVISI event exists.
     */
    protected function hasOrderPickedUpBeforeMutation(array $order, ?string $mutUtc, array &$doneOutCache): bool
    {
        $soName = (string) ($order['name'] ?? '');
        $rStatus = strtolower(trim((string) ($order['rental_status'] ?? '')));
        $actualStartUtc = !empty($order['actual_start_rental']) ? (string) $order['actual_start_rental'] : null;

        if ($soName === '' || (!in_array($rStatus, ['return', 'returned'], true) && $actualStartUtc === null)) {
            return false;
        }

        if (!array_key_exists($soName, $doneOutCache)) {
            $doneOutCache[$soName] = null;
            try {
                $picks = $this->odooService->execute('stock.picking', 'search_read', [
                    [
                        ['origin', '=', $soName],
                        ['state', '=', 'done'],
                        ['picking_type_id.code', '=', 'outgoing'],
                    ]
                ], [
                    'fields' => ['date_done'],
                    'order'  => 'date_done asc, id asc',
                    'limit'  => 1,
                ]);
                if (!empty($picks[0]['date_done'])) {
                    $doneOutCache[$soName] = (string) $picks[0]['date_done'];
                }
            } catch (\Exception $e) {
                Log::warning('REVISI stock.picking pickup check failed for ' . $soName . ': ' . $e->getMessage());
            }
        }

        $doneUtc = $doneOutCache[$soName];
        if ($doneUtc !== null) {
            return $mutUtc === null || $mutUtc >= $doneUtc;
        }

        if ($actualStartUtc === null) {
            return false;
        }

        return $mutUtc === null || $mutUtc >= $actualStartUtc;
    }

    /**
     * Parse Odoo UTC datetime string and convert to Asia/Jakarta date string (Y-m-d).
     */
    public function parseOdooDate(?string $dtStr): ?string
    {
        if (empty($dtStr)) {
            return null;
        }
        try {
            return Carbon::parse($dtStr, 'UTC')->setTimezone('Asia/Jakarta')->format('Y-m-d');
        } catch (\Exception $e) {
            return substr($dtStr, 0, 10);
        }
    }
}
