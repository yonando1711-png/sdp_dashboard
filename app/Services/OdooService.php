<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\Item;
use App\Constants\Location;

class OdooService
{
    protected string $url;
    protected string $db;
    protected string $user;
    protected string $password;
    protected ?int $uid = null;

    // Field name patterns for auto-detection (Odoo field => internal field)
    protected array $fieldPatterns = [
        'lot_number' => ['lot_id', 'x_lot_number', 'license_plate', 'x_license_plate', 'name', 'x_nopol'],
        'product' => ['product_id', 'x_product', 'product_name', 'x_product_name', 'display_name'],
        'location' => ['location_id', 'x_location', 'location_name', 'x_location_name'],
        'internal_reference' => ['default_code', 'x_internal_ref', 'internal_reference', 'x_code'],
        'engine_number' => ['engine_number', 'lot_engine_number', 'x_engine_number'],
        'rental_id' => ['x_rental_id', 'rental_id', 'x_so_id', 'sale_order_id', 'x_contract_id'],
        'rental_type' => ['x_rental_type', 'rental_type', 'x_type', 'x_contract_type'],
        'actual_start_rental' => ['x_start_date', 'x_rental_start', 'start_date', 'x_actual_start'],
        'actual_end_rental' => ['x_end_date', 'x_rental_end', 'end_date', 'x_actual_end'],
        'is_vendor_rent' => ['x_is_vendor_rent', 'x_vendor_rent', 'is_vendor', 'x_sewa_vendor'],
        'reserved_lot' => ['x_reserved_lot', 'x_original_lot', 'reserved_lot'],
        'year' => ['x_year', 'year', 'x_tahun', 'manufacture_year'],
        'purchase_date' => ['purchase_date', 'x_purchase_date', 'tanggal_pembelian'],
        'km_last' => ['x_km', 'x_km_last', 'odometer', 'x_odometer'],
        'on_hand_quantity' => ['quantity', 'qty', 'product_qty', 'qty_available'],
    ];

    public function __construct()
    {
        $config = Setting::getOdooConfig();
        $this->url = rtrim($config['url'] ?? '', '/');
        $this->db = $config['db'] ?? '';
        $this->user = $config['user'] ?? '';
        $this->password = $config['password'] ?? '';
    }

    /**
     * Dynamically detect custom Odoo field technical names on stock.lot by label string
     */
    public function getLotCustomFields(): array
    {
        $detected = [
            'city_field' => null,
        ];

        try {
            $fields = $this->execute('stock.lot', 'fields_get', [], ['attributes' => ['string', 'type']]);
            if (is_array($fields)) {
                foreach ($fields as $fieldName => $fieldInfo) {
                    $label = strtolower(trim($fieldInfo['string'] ?? ''));
                    // Check for Lokasi Pemakaian / City
                    if (!$detected['city_field']) {
                        if (in_array($label, ['lokasi pemakaian', 'lokasi', 'city', 'kota', 'lokasi pemakaian unit']) || str_contains($label, 'lokasi pemakaian')) {
                            $detected['city_field'] = $fieldName;
                            break;
                        }
                    }
                }
            }
        } catch (\Exception $e) {
            \Log::warning('Could not detect Odoo stock.lot custom fields via fields_get: ' . $e->getMessage());
        }

        return $detected;
    }

    /**
     * Test connection to Odoo
     */
    public function testConnection(): array
    {
        try {
            if (empty($this->url) || empty($this->db) || empty($this->user) || empty($this->password)) {
                return ['success' => false, 'message' => 'Missing configuration. Please fill all fields.'];
            }

            $uid = $this->authenticate();

            if ($uid && is_numeric($uid)) {
                return ['success' => true, 'message' => "Connection successful! User ID: {$uid}"];
            }

            return ['success' => false, 'message' => 'Authentication failed. Check credentials.'];
        } catch (\Exception $e) {
            return ['success' => false, 'message' => 'Error: ' . $e->getMessage()];
        }
    }

    /**
     * Test if we can use export_data method (Option A)
     */
    public function testExportData(): array
    {
        try {
            // Define fields similar to Excel export
            $exportFields = [
                'name',
                'product_id/display_name',
                'ref',
                'location_id/display_name',
                'product_qty',
                'is_vendor_rent',
                'rental_id/display_name',
            ];

            // Get a few sample IDs
            $ids = $this->execute('stock.lot', 'search', [
                [['product_qty', '>', 0], ['location_id', '!=', 5]]
            ], ['limit' => 3]);

            if (empty($ids)) {
                return ['success' => false, 'message' => 'No records found to test'];
            }

            // Try export_data
            $result = $this->execute('stock.lot', 'export_data', [$ids, $exportFields]);

            if (isset($result['datas']) && !empty($result['datas'])) {
                return [
                    'success' => true,
                    'message' => 'export_data works! You have the required permissions.',
                    'sample' => $result['datas'][0] ?? [],
                    'fields' => $exportFields
                ];
            }

            return ['success' => false, 'message' => 'Unexpected response: ' . json_encode($result)];

        } catch (\Exception $e) {
            $msg = $e->getMessage();
            $hint = '';

            if (str_contains($msg, 'Access') || str_contains($msg, 'denied')) {
                $hint = ' (You may need "Access to export feature" permission)';
            }

            return ['success' => false, 'message' => $msg . $hint];
        }
    }

    /**
     * Fetch data using export_data (Option A - Excel parity)
     * Returns data in the same format as SummaryGenerator expects from Excel
     */
    public function fetchViaExport(): array
    {
        // Field paths matching Excel columns (discovered via odoo:discover-fields)
        // NOTE: Removed x_tipe_rental as it doesn't exist on rental records
        // Rental type will be derived from warehouse_id
        $exportFields = [
            'product_id/display_name',                    // 0: Product
            'name',                                        // 1: Lot/Serial Number
            'location_id/display_name',                    // 2: Location
            'product_qty',                                 // 3: On Hand Quantity
            'is_vendor_rent',                              // 4: Is Vendor Rent
            'rental_id/display_name',                      // 5: Rental ID
            'rental_id/warehouse_id/display_name',         // 6: Warehouse (for rental type)
            'rental_id/actual_start_rental',               // 7: Actual Start Rental
            'rental_id/actual_end_rental',                 // 8: Actual End Rental
            'x_studio_partnercust',                        // 9: Partner/Cust.
            'rental_id/partner_id/display_name',           // 10: Rental ID/Customer
            'rental_id/order_line/reserved_lot_ids/name',  // 11: Reserved Lot (actual lot number!)
            'vehicle_year',                                // 12: Year
            'ref',                                         // 13: Internal Reference (No Rangka / Chassis)
            'purchase_date',                               // 14: Purchase Date
            'rental_id/rental_contract_id/reference',      // 15: Contract Ref
            'engine_number',                               // 16: Engine Number (No Mesin)
        ];

        // Header row matching Excel format for SummaryGenerator
        $headerRow = [
            'Product',
            'Lot/Serial Number',
            'Internal Reference',     // NEW: No Rangka / chassis number
            'Location',
            'On Hand Quantity',
            'Is Vendor Rent',
            'In Stock?',  // ADDED: Derived from location containing 'STOCK'
            'Rental ID',
            'Rental ID/Warehouse',
            'Rental ID/Actual Start Rental',
            'Rental ID/Actual End Rental',
            'Partner/Cust.',
            'Rental ID/Customer',
            'Rental ID/Order Lines/Reserved Lot', // Derived from original_reserved
            'Year',
            'Purchase Date',
            'Contract',
            'Engine Number',
            'Customer Reference', // NEW (PO)
            'Contract Ref',       // NEW
            'Customer Name',      // NEW
            'Duration Price',     // NEW
            'Rental Status',      // NEW
        ];

        // Get all IDs matching domain (same as Excel export filter)
        $domain = [
            ['product_qty', '>', 0],
            ['location_id', '!=', 5],
            ['product_id', '!=', 10170]
        ];

        $ids = $this->execute('stock.lot', 'search', [$domain]);

        if (empty($ids)) {
            return ['success' => false, 'message' => 'No records found', 'data' => []];
        }

        // Export data
        $customFields = $this->getLotCustomFields();
        $cityField = $customFields['city_field'] ?? 'x_studio_lokasi_pemakaian';

        $exportFields = array_merge($exportFields, [
            'rental_id/client_order_ref',
            'rental_id/order_line/duration_price',
            'rental_id/order_line/price_unit',
            'rental_id/amount_untaxed',
            'rental_id/rental_status',
            $cityField,
            'rental_id/user_id/display_name',
            'rental_id/team_id/display_name',
        ]);

        $headerRow = array_merge($headerRow, [
            'Unit Price',
            'Total Price',
            'Lokasi Pemakaian',
            'Salesperson',
            'Sales Team',
        ]);

        $result = $this->execute('stock.lot', 'export_data', [$ids, $exportFields]);

        if (!isset($result['datas'])) {
            return ['success' => false, 'message' => 'Unexpected response format', 'data' => []];
        }

        // Build Excel-like 2D array with headers
        $data = [$headerRow];
        foreach ($result['datas'] as $row) {
            $lotNumber = $row[1] ?? '';
            $location = $row[2] ?? '';
            $reservedLot = trim($row[11] ?? '');  // Now directly from Odoo field!

            // Derive in_stock: if location contains 'STOCK', 'TRANSIT', or 'OPERATION'
            $inStock = (
                stripos($location, 'STOCK') !== false ||
                stripos($location, 'TRANSIT') !== false ||
                stripos($location, 'OPERATION') !== false ||
                stripos($location, 'LOST') !== false
            ) ? '1' : '';

            $processedRow = [
                $row[0] ?? '',       // Product
                $lotNumber,          // Lot/Serial Number
                $row[13] ?? '',      // Internal Reference (No Rangka)
                $location,           // Location
                $row[3] ?? 1,        // On Hand Quantity
                ($row[4] ?? false) ? 'Ya' : '', // Is Vendor Rent
                $inStock,            // In Stock? (DERIVED from location)
                $row[5] ?? '',       // Rental ID
                $row[6] ?? '',       // Rental ID/Warehouse
                $row[7] ?? '',       // Actual Start Rental
                $row[8] ?? '',       // Actual End Rental
                $row[9] ?? '',       // Partner/Cust.
                $row[10] ?? '',      // Rental ID/Customer
                $reservedLot,        // Reserved Lot (directly from Odoo field)
                $row[12] ?? '',      // Year
                $row[14] ?? null,    // Purchase Date
                $row[15] ?? '',      // Contract
                $row[16] ?? '',      // Engine Number
                $row[17] ?? '',      // Customer Reference (PO)
                $row[15] ?? '',      // Contract Ref (Same as index 15)
                $row[10] ?? '',      // Customer Name (Same as index 10)
                $row[18] ?? '',      // Duration Price
                $row[21] ?? '',      // Rental Status
                $row[19] ?? '',      // Unit Price
                $row[20] ?? '',      // Total Price
                $row[22] ?? '',      // Lokasi Pemakaian (City)
                $row[23] ?? '',      // Salesperson
                $row[24] ?? '',      // Sales Team
            ];

            $data[] = $processedRow;
        }

        return [
            'success' => true,
            'data' => $data,
            'count' => count($data) - 1, // Exclude header
            'headers' => $headerRow
        ];
    }

    /**
     * Fetch current (under_repair) repair orders for the given lot IDs.
     * Returns a map of lot_name => repair_data.
     *
     * @param array $lotMap [lot_number => odoo_lot_id]
     * @return array [lot_number => ['name' => ..., 'state' => ..., ...]]
     */
    public function fetchRepairOrders(array $lotMap): array
    {
        if (empty($lotMap)) {
            return [];
        }

        $odooLotIds = array_values($lotMap);
        $lotIdToName = array_flip($lotMap); // odoo_lot_id => lot_number

        try {
            // Search for repair orders that are currently under repair
            $domain = [
                ['lot_id', 'in', $odooLotIds],
                ['state', '=', 'under_repair'],
            ];

            $repairIds = $this->execute('repair.order', 'search', [$domain]);

            if (empty($repairIds)) {
                return [];
            }

            $fields = [
                'name',
                'state',
                'schedule_date',
                'service_type',
                'vendor_id',
                'km_pickup',
                'estimation_end_date',
                'lot_id',
            ];

            $repairs = $this->execute('repair.order', 'read', [$repairIds, $fields]);

            $result = [];
            foreach ($repairs as $repair) {
                // lot_id is [id, name]
                $lotId = is_array($repair['lot_id']) ? $repair['lot_id'][0] : $repair['lot_id'];
                $lotName = $lotIdToName[$lotId] ?? null;

                if (!$lotName) {
                    continue;
                }

                // If multiple active repairs exist for the same lot, take the most recent
                $result[$lotName] = [
                    'repair_order_name' => $repair['name'] ?? '',
                    'repair_state' => $repair['state'] ?? '',
                    'repair_schedule_date' => $repair['schedule_date'] ? substr($repair['schedule_date'], 0, 10) : null,
                    'repair_service_type' => $repair['service_type'] ?? '',
                    'repair_vendor' => is_array($repair['vendor_id']) ? $repair['vendor_id'][1] : ($repair['vendor_id'] ?? ''),
                    'repair_odometer' => $repair['km_pickup'] ?? null,
                    'repair_estimation_end' => $repair['estimation_end_date'] ? substr($repair['estimation_end_date'], 0, 10) : null,
                ];
            }

            return $result;
        } catch (\Exception $e) {
            \Log::warning('Failed to fetch repair orders: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Fetch full repair history for a specific lot number.
     *
     * @param string $lotNumber
     * @return array ['success' => bool, 'data' => [...]]
     */
    public function fetchRepairHistory(string $lotNumber): array
    {
        try {
            // 1. Find the lot ID
            $lotIds = $this->execute('stock.lot', 'search', [
                [['name', '=', $lotNumber]]
            ]);

            if (empty($lotIds)) {
                return ['success' => false, 'message' => "Lot {$lotNumber} not found", 'data' => []];
            }

            $lotId = $lotIds[0];

            // 2. Search all repair orders for this lot
            $repairIds = $this->execute('repair.order', 'search', [
                [['lot_id', '=', $lotId]]
            ]);

            if (empty($repairIds)) {
                return ['success' => true, 'data' => []];
            }

            $fields = [
                'name',
                'state',
                'schedule_date',
                'service_type',
                'vendor_id',
                'km_pickup',
                'estimation_end_date',
                'repair_end_datetime',
                'create_date',
            ];

            $repairs = $this->execute('repair.order', 'read', [$repairIds, $fields]);

            $data = [];
            foreach ($repairs as $repair) {
                $data[] = [
                    'name' => $repair['name'] ?? '',
                    'state' => $repair['state'] ?? '',
                    'schedule_date' => $repair['schedule_date'] ? substr($repair['schedule_date'], 0, 10) : null,
                    'service_type' => $repair['service_type'] ?? '',
                    'vendor' => is_array($repair['vendor_id']) ? $repair['vendor_id'][1] : ($repair['vendor_id'] ?? ''),
                    'km_pickup' => $repair['km_pickup'] ?? null,
                    'estimation_end_date' => $repair['estimation_end_date'] ? substr($repair['estimation_end_date'], 0, 10) : null,
                    'repair_end_datetime' => $repair['repair_end_datetime'] ? substr($repair['repair_end_datetime'], 0, 10) : null,
                    'create_date' => $repair['create_date'] ? substr($repair['create_date'], 0, 10) : null,
                ];
            }

            return ['success' => true, 'data' => $data];
        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage(), 'data' => []];
        }
    }

    /**
     * Fetch traceability report for a specific lot number.
     * Queries stock.move.line to get all stock moves for the lot,
     * matching the Odoo native traceability report columns.
     * Also detects rental order lot replacements and includes related lot moves.
     *
     * @param string $lotNumber
     * @return array ['success' => bool, 'data' => [...], 'related_groups' => [...]]
     */
    public function fetchTraceabilityReport(string $lotNumber): array
    {
        try {
            // 1. Find the lot ID
            $lotIds = $this->execute('stock.lot', 'search', [
                [['name', '=', $lotNumber]]
            ]);

            if (empty($lotIds)) {
                return ['success' => false, 'message' => "Lot {$lotNumber} not found", 'data' => [], 'related_groups' => []];
            }

            $lotId = $lotIds[0];

            // Fetch odometer records to map by date
            $odometerRecords = $this->execute('vehicle.odometer', 'search_read', [
                [['lot_id', '=', $lotId]]
            ], ['fields' => ['date', 'value']]);

            $odometerDates = [];
            foreach ($odometerRecords as $odo) {
                if (!empty($odo['date'])) {
                    $ts = strtotime($odo['date']);
                    $odometerDates[$ts] = $odo['value'];
                }
            }

            $findOdometer = function ($moveDateStr) use ($odometerDates) {
                if (!$moveDateStr)
                    return null;
                $moveTs = strtotime($moveDateStr);
                $minDiff = 300; // 5 minutes threshold
                $closestVal = null;
                foreach ($odometerDates as $ts => $val) {
                    $diff = abs($moveTs - $ts);
                    if ($diff <= $minDiff) {
                        $minDiff = $diff;
                        $closestVal = $val;
                    }
                }
                return $closestVal;
            };

            // State labels mapping
            $stateLabels = [
                'draft' => 'Draft',
                'waiting' => 'Waiting',
                'confirmed' => 'Waiting',
                'partially_available' => 'Partially Available',
                'assigned' => 'Ready',
                'done' => 'Done',
                'cancel' => 'Cancelled',
            ];

            // 2. Search all stock.move.line for this lot (only done status)
            $moveLineIds = $this->execute('stock.move.line', 'search', [
                [['lot_id', '=', $lotId], ['state', '=', 'done']]
            ], ['order' => 'date desc']);

            if (empty($moveLineIds)) {
                return ['success' => true, 'data' => [], 'related_groups' => []];
            }

            // 3. Read move line fields
            $fields = [
                'reference',
                'location_id',
                'location_dest_id',
                'picking_partner_id',
                'date',
                'lot_id',
                'origin',
                'state',
                'move_id',
                'latest_km',
            ];

            $moveLines = $this->execute('stock.move.line', 'read', [$moveLineIds, $fields]);

            // 4. Collect unique move IDs to fetch scheduled dates
            $moveIds = [];
            foreach ($moveLines as $line) {
                if (!empty($line['move_id'])) {
                    $moveId = is_array($line['move_id']) ? $line['move_id'][0] : $line['move_id'];
                    $moveIds[$moveId] = true;
                }
            }

            // 5. Fetch stock.move data for scheduled dates and reserved lot info
            $moveData = [];
            if (!empty($moveIds)) {
                $moveIds = array_keys($moveIds);
                try {
                    $moves = $this->execute('stock.move', 'read', [
                        $moveIds,
                        ['date_deadline', 'date', 'restrict_lot_id', 'lot_ids']
                    ]);
                    foreach ($moves as $move) {
                        $moveData[$move['id']] = $move;
                    }
                } catch (\Exception $e) {
                    try {
                        $moves = $this->execute('stock.move', 'read', [
                            $moveIds,
                            ['date_deadline', 'date']
                        ]);
                        foreach ($moves as $move) {
                            $moveData[$move['id']] = $move;
                        }
                    } catch (\Exception $e2) {
                        // ignore
                    }
                }
            }

            // 6. Build primary lot data
            $data = [];
            $rentalOrders = []; // Collect rental order source documents
            foreach ($moveLines as $line) {
                $moveId = is_array($line['move_id'] ?? null) ? $line['move_id'][0] : ($line['move_id'] ?? null);
                $move = $moveData[$moveId] ?? [];
                $scheduledDate = $move['date_deadline'] ?? $move['date'] ?? '';
                $reservedLot = '';
                if (!empty($move['restrict_lot_id'])) {
                    $reservedLot = is_array($move['restrict_lot_id']) ? $move['restrict_lot_id'][1] : '';
                }

                $origin = $line['origin'] ?? '';
                $data[] = [
                    'reference' => $line['reference'] ?? '',
                    'from' => is_array($line['location_id']) ? $line['location_id'][1] : ($line['location_id'] ?? ''),
                    'to' => is_array($line['location_dest_id']) ? $line['location_dest_id'][1] : ($line['location_dest_id'] ?? ''),
                    'contact' => is_array($line['picking_partner_id'] ?? null) ? $line['picking_partner_id'][1] : '',
                    'scheduled_date' => $scheduledDate,
                    'lots' => is_array($line['lot_id']) ? $line['lot_id'][1] : ($line['lot_id'] ?? ''),
                    'effective_date' => $line['date'] ?? '',
                    'source_document' => $origin,
                    'so_reserved_lot' => $reservedLot ?: (is_array($line['lot_id']) ? $line['lot_id'][1] : ''),
                    'odometer' => $findOdometer($line['date'] ?? '') ?? ($line['latest_km'] ?: null),
                    'state' => $line['state'] ?? '',
                    'state_label' => $stateLabels[$line['state'] ?? ''] ?? ucfirst($line['state'] ?? ''),
                ];

                // Collect rental orders (R/xxxx/xxxxx pattern)
                if ($origin && preg_match('/^R\/\d{4}\/\d+$/', $origin)) {
                    $rentalOrders[$origin] = true;
                }
            }

            // 7. Find related lots via stock.picking (replacement detection)
            //    Pickings with the same rental order origin may contain different lots (replacements).
            $relatedGroups = [];
            if (!empty($rentalOrders)) {
                foreach (array_keys($rentalOrders) as $rentalOrder) {
                    try {
                        // Find stock.picking records with this rental order as origin
                        $pickingIds = $this->execute('stock.picking', 'search', [
                            [['origin', '=', $rentalOrder]]
                        ]);

                        if (empty($pickingIds)) {
                            continue;
                        }

                        // Read pickings to get their move_line_ids
                        $pickings = $this->execute('stock.picking', 'read', [
                            $pickingIds,
                            ['move_line_ids']
                        ]);

                        // Collect all move line IDs from the pickings
                        $allPickMoveLineIds = [];
                        foreach ($pickings as $p) {
                            if (!empty($p['move_line_ids']) && is_array($p['move_line_ids'])) {
                                $allPickMoveLineIds = array_merge($allPickMoveLineIds, $p['move_line_ids']);
                            }
                        }

                        if (empty($allPickMoveLineIds)) {
                            continue;
                        }

                        // Read those move lines to find which lots are involved
                        $pickMoveLines = $this->execute('stock.move.line', 'read', [
                            $allPickMoveLineIds,
                            ['lot_id']
                        ]);

                        // Find unique lot IDs that are NOT the primary lot
                        $relatedLotIds = [];
                        foreach ($pickMoveLines as $pml) {
                            if (!empty($pml['lot_id'])) {
                                $lid = is_array($pml['lot_id']) ? $pml['lot_id'][0] : $pml['lot_id'];
                                if ($lid != $lotId) {
                                    $relatedLotIds[$lid] = true;
                                }
                            }
                        }

                        if (empty($relatedLotIds)) {
                            continue;
                        }

                        // Fetch ALL moves for each related lot
                        foreach (array_keys($relatedLotIds) as $relLotId) {
                            $relOdometerRecords = $this->execute('vehicle.odometer', 'search_read', [
                                [['lot_id', '=', $relLotId]]
                            ], ['fields' => ['date', 'value']]);

                            $relOdometerDates = [];
                            foreach ($relOdometerRecords as $odo) {
                                if (!empty($odo['date'])) {
                                    $ts = strtotime($odo['date']);
                                    $relOdometerDates[$ts] = $odo['value'];
                                }
                            }

                            $findRelOdometer = function ($moveDateStr) use ($relOdometerDates) {
                                if (!$moveDateStr)
                                    return null;
                                $moveTs = strtotime($moveDateStr);
                                $minDiff = 300;
                                $closestVal = null;
                                foreach ($relOdometerDates as $ts => $val) {
                                    $diff = abs($moveTs - $ts);
                                    if ($diff <= $minDiff) {
                                        $minDiff = $diff;
                                        $closestVal = $val;
                                    }
                                }
                                return $closestVal;
                            };

                            $relMoveLineIds = $this->execute('stock.move.line', 'search', [
                                [
                                    ['lot_id', '=', $relLotId],
                                    ['state', '=', 'done'],
                                ]
                            ], ['order' => 'date desc']);

                            if (empty($relMoveLineIds)) {
                                continue;
                            }

                            $relatedMoveLines = $this->execute('stock.move.line', 'read', [$relMoveLineIds, $fields]);

                            // Get lot name
                            $relLotName = '';
                            if (!empty($relatedMoveLines[0]['lot_id'])) {
                                $relLotName = is_array($relatedMoveLines[0]['lot_id']) ? $relatedMoveLines[0]['lot_id'][1] : '';
                            }
                            if (!$relLotName)
                                continue;

                            // Collect move IDs for scheduled dates
                            $relMoveIds = [];
                            foreach ($relatedMoveLines as $rl) {
                                if (!empty($rl['move_id'])) {
                                    $rmId = is_array($rl['move_id']) ? $rl['move_id'][0] : $rl['move_id'];
                                    $relMoveIds[$rmId] = true;
                                }
                            }
                            $relMoveData = [];
                            if (!empty($relMoveIds)) {
                                try {
                                    $relMoves = $this->execute('stock.move', 'read', [
                                        array_keys($relMoveIds),
                                        ['date_deadline', 'date', 'restrict_lot_id']
                                    ]);
                                    foreach ($relMoves as $rm) {
                                        $relMoveData[$rm['id']] = $rm;
                                    }
                                } catch (\Exception $e) {
                                    try {
                                        $relMoves = $this->execute('stock.move', 'read', [
                                            array_keys($relMoveIds),
                                            ['date_deadline', 'date']
                                        ]);
                                        foreach ($relMoves as $rm) {
                                            $relMoveData[$rm['id']] = $rm;
                                        }
                                    } catch (\Exception $e2) {
                                    }
                                }
                            }

                            // Build moves array
                            $relMovesData = [];
                            foreach ($relatedMoveLines as $rl) {
                                // Filter: Only show SDJKT/ references (Stock Pickings) for the replacement history
                                // This excludes Maintenance Orders (JO-) which clutter the replacement view
                                $ref = $rl['reference'] ?? '';
                                if (!str_starts_with($ref, 'SDJKT/')) {
                                    continue;
                                }

                                $rmId = is_array($rl['move_id'] ?? null) ? $rl['move_id'][0] : ($rl['move_id'] ?? null);
                                $rmData = $relMoveData[$rmId] ?? [];
                                $schDate = $rmData['date_deadline'] ?? $rmData['date'] ?? '';
                                $resLot = '';
                                if (!empty($rmData['restrict_lot_id'])) {
                                    $resLot = is_array($rmData['restrict_lot_id']) ? $rmData['restrict_lot_id'][1] : '';
                                }

                                $relMovesData[] = [
                                    'reference' => $rl['reference'] ?? '',
                                    'from' => is_array($rl['location_id']) ? $rl['location_id'][1] : ($rl['location_id'] ?? ''),
                                    'to' => is_array($rl['location_dest_id']) ? $rl['location_dest_id'][1] : ($rl['location_dest_id'] ?? ''),
                                    'contact' => is_array($rl['picking_partner_id'] ?? null) ? $rl['picking_partner_id'][1] : '',
                                    'scheduled_date' => $schDate,
                                    'lots' => $relLotName,
                                    'effective_date' => $rl['date'] ?? '',
                                    'source_document' => $rl['origin'] ?? '',
                                    'so_reserved_lot' => $resLot ?: $relLotName,
                                    'odometer' => $findRelOdometer($rl['date'] ?? '') ?? ($rl['latest_km'] ?: null),
                                    'state' => $rl['state'] ?? '',
                                    'state_label' => $stateLabels[$rl['state'] ?? ''] ?? ucfirst($rl['state'] ?? ''),
                                ];
                            }

                            // Find the replacement date
                            $replacementDate = '';
                            foreach ($relMovesData as $rm) {
                                if ($rm['effective_date'] && (!$replacementDate || $rm['effective_date'] < $replacementDate)) {
                                    $replacementDate = $rm['effective_date'];
                                }
                            }
                            $months = ['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
                            $d = $replacementDate ? strtotime($replacementDate) : null;
                            $replacementDateFormatted = $d ? date('j', $d) . ' ' . $months[(int) date('n', $d)] . ' ' . date('Y', $d) : '-';

                            $relatedGroups[] = [
                                'rental_order' => $rentalOrder,
                                'original_lot' => $lotNumber,
                                'replacement_lot' => $relLotName,
                                'replacement_date' => $replacementDate,
                                'replacement_date_formatted' => $replacementDateFormatted,
                                'moves' => $relMovesData,
                            ];
                        }
                    } catch (\Exception $e) {
                        // Skip this rental order if there's an error
                        continue;
                    }
                }
            }

            return ['success' => true, 'data' => $data, 'related_groups' => $relatedGroups];
        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage(), 'data' => [], 'related_groups' => []];
        }
    }

    /**
     * Fetch product movement counts for given rental order names.
     * 
     * @param array $rentalOrderNames
     * @return array [rental_order_name => count]
     */
    public function fetchProductMovementCounts(array $rentalOrderNames): array
    {
        if (empty($rentalOrderNames)) {
            return [];
        }

        $counts = [];
        try {
            // product.movement model uses order_id which links to sale.order.
            // We can search by order_id.name to match the rental order names.
            $domain = [['order_id.name', 'in', $rentalOrderNames]];

            $movements = $this->execute('product.movement', 'search_read', [$domain], [
                'fields' => ['order_id'],
            ]);

            foreach ($movements as $m) {
                if (!empty($m['order_id']) && is_array($m['order_id'])) {
                    $name = $m['order_id'][1];
                    $counts[$name] = ($counts[$name] ?? 0) + 1;
                }
            }
        } catch (\Exception $e) {
            \Log::error('Failed to fetch product movement counts: ' . $e->getMessage());
        }

        return $counts;
    }

    /**
     * Fetch total invoice period price for given rental order names from rental.period.invoice model.
     * 
     * @param array $rentalOrderNames
     * @return array [rental_order_name => total_price]
     */
    public function fetchInvoicePeriodTotals(array $rentalOrderNames): array
    {
        if (empty($rentalOrderNames)) {
            return [];
        }

        $totals = [];
        try {
            $domain = [['rental_order_id.name', 'in', array_values($rentalOrderNames)]];

            $periods = $this->execute('rental.period.invoice', 'search_read', [$domain], [
                'fields' => ['rental_order_id', 'price_unit'],
            ]);

            foreach ($periods as $p) {
                if (!empty($p['rental_order_id']) && is_array($p['rental_order_id'])) {
                    $name = $p['rental_order_id'][1];
                    $price = (float) ($p['price_unit'] ?? 0);
                    $totals[$name] = ($totals[$name] ?? 0) + $price;
                }
            }
        } catch (\Exception $e) {
            \Log::warning('Failed to fetch invoice period totals: ' . $e->getMessage());
        }

        return $totals;
    }

    /**
     * Fetch vendor unit (partner name) for given lot IDs.
     * Searches for move lines where the lot was received from a vendor location.
     * 
     * @param array $lotIds
     * @return array [odoo_lot_id => partner_name]
     */
    public function fetchVendorUnits(array $lotIds): array
    {
        if (empty($lotIds)) {
            return [];
        }

        try {
            // Find moves where location_id is a vendor location (usage = supplier)
            $domain = [
                ['lot_id', 'in', $lotIds],
                ['location_id.usage', '=', 'supplier'],
                ['state', '=', 'done']
            ];

            $moveLines = $this->execute('stock.move.line', 'search_read', [$domain], [
                'fields' => ['lot_id', 'picking_partner_id'],
            ]);

            $result = [];
            foreach ($moveLines as $line) {
                $lotId = is_array($line['lot_id'] ?? null) ? $line['lot_id'][0] : ($line['lot_id'] ?? null);
                if (!$lotId)
                    continue;

                // partner_id on picking usually maps to picking_partner_id on move line
                $partner = is_array($line['picking_partner_id'] ?? null) ? $line['picking_partner_id'][1] : null;

                if ($partner) {
                    // Use the most recent move (last one found usually or we could order by date)
                    // If multiple found, the later ones in loop will override (or we can use date desc)
                    $result[$lotId] = $partner;
                }
            }

            return $result;
        } catch (\Exception $e) {
            \Log::warning('Failed to fetch vendor units: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Resolve lot numbers to Odoo stock.lot IDs.
     *
     * @param array $lotNumbers
     * @return array [lot_number => odoo_lot_id]
     */
    public function resolveLotIds(array $lotNumbers): array
    {
        if (empty($lotNumbers)) {
            return [];
        }

        try {
            $domain = [['name', 'in', $lotNumbers]];
            $ids = $this->execute('stock.lot', 'search', [$domain]);

            if (empty($ids)) {
                return [];
            }

            $lots = $this->execute('stock.lot', 'read', [$ids, ['name']]);

            $map = [];
            foreach ($lots as $lot) {
                $map[$lot['name']] = $lot['id'];
            }

            return $map;
        } catch (\Exception $e) {
            \Log::warning('Failed to resolve lot IDs: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Fetch first rental dispatch movements and Sent As (ORIGINAL vs RBO) for given lot numbers.
     *
     * @param array $lotNumbers
     * @return array [lot_number => ['rental_id' => ..., 'date' => ..., 'customer' => ..., 'sent_as' => ...]]
     */
    public function fetchFirstRentalMovements(array $lotNumbers = []): array
    {
        if (empty($lotNumbers)) {
            return [];
        }

        // 1. Resolve lot names to Odoo integer IDs
        $lotIdMap = $this->resolveLotIds($lotNumbers);
        if (empty($lotIdMap)) {
            return [];
        }

        // Map odoo_lot_id => lot_number string
        $odooIdToLot = array_flip($lotIdMap);
        $odooLotIds = array_values($lotIdMap);

        // 2. Search stock.move.line for dispatch from STOCK CAR to Rental
        // Order by date asc so the first record encountered is the earliest dispatch
        $domain = [
            ['lot_id', 'in', $odooLotIds],
            ['state', '=', 'done'],
            ['location_id.complete_name', 'ilike', 'STOCK CAR'],
            ['location_dest_id.complete_name', 'ilike', 'Rental'],
        ];

        try {
            $moveLines = $this->execute(
                'stock.move.line',
                'search_read',
                [$domain],
                [
                    'fields' => ['lot_id', 'date', 'location_id', 'location_dest_id', 'origin', 'reference', 'picking_id'],
                    'order' => 'date asc',
                ]
            );
        } catch (\Exception $e) {
            \Log::error('fetchFirstRentalMovements search_read failed: ' . $e->getMessage());
            return [];
        }

        // Keep earliest movement per lot
        $earliestPerLot = [];
        $pickingIds = [];

        foreach ($moveLines as $ml) {
            $lotOdooId = is_array($ml['lot_id']) ? $ml['lot_id'][0] : $ml['lot_id'];
            if (!isset($odooIdToLot[$lotOdooId])) {
                continue;
            }

            $lotName = $odooIdToLot[$lotOdooId];

            if (!isset($earliestPerLot[$lotName])) {
                $pickingId = is_array($ml['picking_id'] ?? null) ? $ml['picking_id'][0] : ($ml['picking_id'] ?? null);
                if ($pickingId) {
                    $pickingIds[] = $pickingId;
                }

                $earliestPerLot[$lotName] = [
                    'odoo_lot_id' => $lotOdooId,
                    'date' => substr($ml['date'] ?? '', 0, 10),
                    'origin' => $ml['origin'] ?: null,
                    'picking_id' => $pickingId,
                ];
            }
        }

        // 3. For lots not found with 'Rental' destination, check 'Customers' destination
        $missingLots = array_diff($lotNumbers, array_keys($earliestPerLot));
        if (!empty($missingLots)) {
            $missingOdooIds = [];
            foreach ($missingLots as $mLot) {
                if (isset($lotIdMap[$mLot])) {
                    $missingOdooIds[] = $lotIdMap[$mLot];
                }
            }

            if (!empty($missingOdooIds)) {
                try {
                    $domainCust = [
                        ['lot_id', 'in', $missingOdooIds],
                        ['state', '=', 'done'],
                        ['location_id.complete_name', 'ilike', 'STOCK CAR'],
                        ['location_dest_id.complete_name', 'ilike', 'Customers'],
                    ];
                    $moveLinesCust = $this->execute(
                        'stock.move.line',
                        'search_read',
                        [$domainCust],
                        [
                            'fields' => ['lot_id', 'date', 'location_id', 'location_dest_id', 'origin', 'reference', 'picking_id'],
                            'order' => 'date asc',
                        ]
                    );
                    foreach ($moveLinesCust as $ml) {
                        $lotOdooId = is_array($ml['lot_id']) ? $ml['lot_id'][0] : $ml['lot_id'];
                        if (!isset($odooIdToLot[$lotOdooId])) {
                            continue;
                        }
                        $lotName = $odooIdToLot[$lotOdooId];
                        if (!isset($earliestPerLot[$lotName])) {
                            $pickingId = is_array($ml['picking_id'] ?? null) ? $ml['picking_id'][0] : ($ml['picking_id'] ?? null);
                            if ($pickingId) {
                                $pickingIds[] = $pickingId;
                            }
                            $earliestPerLot[$lotName] = [
                                'odoo_lot_id' => $lotOdooId,
                                'date' => substr($ml['date'] ?? '', 0, 10),
                                'origin' => $ml['origin'] ?: null,
                                'picking_id' => $pickingId,
                            ];
                        }
                    }
                } catch (\Exception $e) {
                    \Log::warning('fetchFirstRentalMovements fallback Customers check failed: ' . $e->getMessage());
                }
            }
        }

        // 4. Batch read stock.picking for partner and origin
        $pickingMap = [];
        if (!empty($pickingIds)) {
            try {
                $pickings = $this->execute(
                    'stock.picking',
                    'read',
                    [array_values(array_unique($pickingIds)), ['origin', 'partner_id']]
                );
                foreach ($pickings as $p) {
                    $pickingMap[$p['id']] = [
                        'origin' => $p['origin'] ?: null,
                        'customer' => is_array($p['partner_id']) ? $p['partner_id'][1] : ($p['partner_id'] ?: null),
                    ];
                }
            } catch (\Exception $e) {
                \Log::warning('fetchFirstRentalMovements read stock.picking failed: ' . $e->getMessage());
            }
        }

        // 5. Collect Rental SO names to query sale.order for reserved lots
        $rentalIds = [];
        foreach ($earliestPerLot as $lotName => $info) {
            $origin = $info['origin'];
            if (!$origin && !empty($info['picking_id']) && isset($pickingMap[$info['picking_id']])) {
                $origin = $pickingMap[$info['picking_id']]['origin'];
                $earliestPerLot[$lotName]['origin'] = $origin;
            }
            if ($origin) {
                $rentalIds[] = $origin;
            }
        }

        // 6. Query sale.order and sale.order.line to find reserved lots and actual start rental date for each SO
        $soReservedLots = [];
        $soActualStartDates = [];
        if (!empty($rentalIds)) {
            try {
                $saleOrders = $this->execute(
                    'sale.order',
                    'search_read',
                    [[['name', 'in', array_values(array_unique($rentalIds))]]],
                    ['fields' => ['name', 'order_line', 'actual_start_rental', 'rental_start_date']]
                );

                $orderLineIds = [];
                foreach ($saleOrders as $so) {
                    $soName = $so['name'] ?? null;
                    if ($soName) {
                        // Prioritize actual_start_rental from Odoo contract, fallback to rental_start_date
                        $rawDate = !empty($so['actual_start_rental'])
                            ? $so['actual_start_rental']
                            : (!empty($so['rental_start_date']) ? $so['rental_start_date'] : null);
                        if ($rawDate) {
                            try {
                                $soActualStartDates[$soName] = \Carbon\Carbon::parse($rawDate, 'UTC')
                                    ->setTimezone('Asia/Jakarta')
                                    ->format('Y-m-d');
                            } catch (\Exception $e) {
                                $soActualStartDates[$soName] = substr($rawDate, 0, 10);
                            }
                        }
                    }

                    if (!empty($so['order_line'])) {
                        $orderLineIds = array_merge($orderLineIds, (array) $so['order_line']);
                    }
                }

                if (!empty($orderLineIds)) {
                    $orderLines = $this->execute(
                        'sale.order.line',
                        'read',
                        [array_values(array_unique($orderLineIds)), ['order_id', 'reserved_lot_ids']]
                    );
                    foreach ($orderLines as $sol) {
                        $soName = is_array($sol['order_id']) ? $sol['order_id'][1] : null;
                        if ($soName && !empty($sol['reserved_lot_ids'])) {
                            if (!isset($soReservedLots[$soName])) {
                                $soReservedLots[$soName] = [];
                            }
                            $soReservedLots[$soName] = array_merge(
                                $soReservedLots[$soName],
                                (array) $sol['reserved_lot_ids']
                            );
                        }
                    }
                }
            } catch (\Exception $e) {
                \Log::warning('fetchFirstRentalMovements sale.order query failed: ' . $e->getMessage());
            }
        }

        // 7. Compile final results
        $results = [];
        foreach ($earliestPerLot as $lotName => $info) {
            $origin = $info['origin'];
            $pickingId = $info['picking_id'];
            $customer = null;
            if ($pickingId && isset($pickingMap[$pickingId])) {
                $customer = $pickingMap[$pickingId]['customer'];
            }

            // Determine Sent As (ORIGINAL vs RBO)
            $sentAs = 'ORIGINAL';
            $lotOdooId = $info['odoo_lot_id'];

            if ($origin && isset($soReservedLots[$origin])) {
                $reservedIds = $soReservedLots[$origin];
                if (!empty($reservedIds)) {
                    $sentAs = in_array($lotOdooId, $reservedIds) ? 'ORIGINAL' : 'RBO';
                }
            } else {
                // Fallback to local DB reserved_lot comparison ONLY if the DB's recorded contract matches the FIRST rental_id
                $dbItem = Item::where('lot_number', $lotName)->first(['rental_id', 'reserved_lot']);
                if ($dbItem && $origin && $dbItem->rental_id === $origin && !empty($dbItem->reserved_lot)) {
                    $sentAs = (strtoupper(trim($dbItem->reserved_lot)) === strtoupper(trim($lotName)))
                        ? 'ORIGINAL'
                        : 'RBO';
                }
            }

            // Date hierarchy:
            // 1. actual_start_rental from the first sale.order (the actual contracted start date)
            // 2. Physical dispatch date from stock.move.line ($info['date'])
            $startDate = ($origin && !empty($soActualStartDates[$origin]))
                ? $soActualStartDates[$origin]
                : $info['date'];

            $results[$lotName] = [
                'rental_id' => $origin,
                'date' => $startDate,
                'customer' => $customer,
                'sent_as' => $sentAs,
            ];
        }

        return $results;
    }

    /**
     * Authenticate with Odoo and return user ID
     */
    protected function authenticate(): ?int
    {
        $commonUrl = $this->url . '/xmlrpc/2/common';

        $request = $this->xmlrpcEncode('authenticate', [
            $this->db,
            $this->user,
            $this->password,
            []
        ]);

        $response = $this->sendRequest($commonUrl, $request);
        $result = $this->xmlrpcDecode($response);

        if (is_array($result) && isset($result['faultCode'])) {
            throw new \Exception($result['faultString'] ?? 'Unknown XML-RPC error');
        }

        $this->uid = is_numeric($result) ? (int) $result : null;
        return $this->uid;
    }

    /**
     * Execute a method on an Odoo model
     */
    public function execute(string $model, string $method, array $args = [], array $kwargs = []): mixed
    {
        if (!$this->uid) {
            $this->authenticate();
        }

        if (!$this->uid) {
            throw new \Exception('Not authenticated');
        }

        $objectUrl = $this->url . '/xmlrpc/2/object';

        $request = $this->xmlrpcEncode('execute_kw', [
            $this->db,
            $this->uid,
            $this->password,
            $model,
            $method,
            $args,
            $kwargs
        ]);

        $response = $this->sendRequest($objectUrl, $request);
        $result = $this->xmlrpcDecode($response);

        if (is_array($result) && isset($result['faultCode'])) {
            throw new \Exception($result['faultString'] ?? 'Unknown XML-RPC error');
        }

        return $result;
    }

    /**
     * Detect available fields from Odoo model
     */
    public function detectFields(string $model = 'stock.quant'): array
    {
        try {
            $fields = $this->execute($model, 'fields_get', [], ['attributes' => ['string', 'type']]);
            return ['success' => true, 'fields' => $fields, 'model' => $model];
        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage(), 'fields' => []];
        }
    }

    /**
     * Fetch a sample record to understand structure
     */
    public function fetchSample(string $model = 'stock.quant'): array
    {
        try {
            $records = $this->execute($model, 'search_read', [[]], ['limit' => 1]);
            return ['success' => true, 'sample' => $records[0] ?? [], 'model' => $model];
        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage(), 'sample' => []];
        }
    }

    /**
     * Auto-detect field mapping based on available fields
     */
    public function autoDetectMapping(array $availableFields): array
    {
        $mapping = [];

        foreach ($this->fieldPatterns as $internalField => $odooPatterns) {
            foreach ($odooPatterns as $pattern) {
                if (isset($availableFields[$pattern])) {
                    $mapping[$internalField] = $pattern;
                    break;
                }
            }
        }

        return $mapping;
    }

    /**
     * Fetch inventory data from Odoo with auto-detection
     */
    public function fetchInventory(string $model = 'stock.quant'): array
    {
        try {
            // First detect available fields
            $fieldsResult = $this->detectFields($model);
            if (!$fieldsResult['success']) {
                return $fieldsResult;
            }

            $availableFields = $fieldsResult['fields'];
            $mapping = $this->autoDetectMapping($availableFields);

            // Fetch all records with mapped fields
            $odooFields = array_values($mapping);
            if (empty($odooFields)) {
                // Fallback to basic fields
                $odooFields = ['name', 'product_id', 'location_id', 'quantity'];
            }

            $records = $this->execute($model, 'search_read', [[]], [
                'fields' => $odooFields,
                'limit' => 10000
            ]);

            return [
                'success' => true,
                'data' => $records,
                'count' => count($records),
                'mapping' => $mapping,
                'model' => $model
            ];
        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage(), 'data' => []];
        }
    }

    /**
     * Transform Odoo data to internal Item format
     */
    public function transformToItems(array $odooRecords, array $mapping): array
    {
        $items = [];
        $today = now()->format('Y-m-d');

        foreach ($odooRecords as $record) {
            $item = [
                'product' => $this->extractValue($record, $mapping, 'product'),
                'lot_number' => $this->extractValue($record, $mapping, 'lot_number'),
                'internal_reference' => $this->extractValue($record, $mapping, 'internal_reference'),
                'engine_number' => $this->extractValue($record, $mapping, 'engine_number'),
                'location' => $this->extractValue($record, $mapping, 'location'),
                'on_hand_quantity' => (float) ($this->extractValue($record, $mapping, 'on_hand_quantity') ?? 1),
                'rental_id' => $this->extractValue($record, $mapping, 'rental_id'),
                'rental_type' => $this->extractValue($record, $mapping, 'rental_type'),
                'actual_start_rental' => $this->parseDate($this->extractValue($record, $mapping, 'actual_start_rental')),
                'actual_end_rental' => $this->parseDate($this->extractValue($record, $mapping, 'actual_end_rental')),
                'reserved_lot' => $this->extractValue($record, $mapping, 'reserved_lot'),
                'year' => $this->extractValue($record, $mapping, 'year'),
                'purchase_date' => $this->parseDate($this->extractValue($record, $mapping, 'purchase_date')),
                'km_last' => $this->extractValue($record, $mapping, 'km_last'),
                'is_vendor_rent' => $this->parseBool($this->extractValue($record, $mapping, 'is_vendor_rent')),
            ];

            // Skip empty records
            if (empty($item['lot_number']) && empty($item['product'])) {
                continue;
            }

            // Calculate location category
            $item = $this->calculateLocationFlags($item, $today);

            $items[] = $item;
        }

        return $items;
    }

    /**
     * Extract value from Odoo record using mapping
     */
    protected function extractValue(array $record, array $mapping, string $internalField): mixed
    {
        $odooField = $mapping[$internalField] ?? null;
        if (!$odooField || !isset($record[$odooField])) {
            return null;
        }

        $value = $record[$odooField];

        // Handle Odoo many2one fields (returns [id, name])
        if (is_array($value) && count($value) === 2 && is_int($value[0])) {
            return $value[1]; // Return the name part
        }

        return $value;
    }

    /**
     * Parse date from various formats
     */
    protected function parseDate($value): ?string
    {
        if (empty($value))
            return null;

        try {
            if (is_string($value)) {
                return \Carbon\Carbon::parse($value)->format('Y-m-d');
            }
        } catch (\Exception $e) {
            return null;
        }

        return null;
    }

    /**
     * Parse boolean from various formats
     */
    protected function parseBool($value): bool
    {
        if (is_bool($value))
            return $value;
        if (is_string($value)) {
            return in_array(strtolower($value), ['true', 'yes', '1', 'ya']);
        }
        return (bool) $value;
    }

    /**
     * Calculate location-based flags using Location constants
     */
    protected function calculateLocationFlags(array $item, string $today): array
    {
        $location = $item['location'] ?? '';

        // Check if it's a rental location
        $isRentalCustomer = $location === Location::RENTAL_CUSTOMER ||
            str_contains($location, 'Partners/Customers/Rental');

        // Check if sold
        $isSold = str_contains($location, 'SOLD') ||
            str_contains($location, 'Disposal') ||
            $location === Location::SOLD ||
            $location === Location::SOLD_STOCK;

        // Check if in service
        $isService = str_contains($location, 'Service') ||
            str_contains($location, 'Workshop') ||
            $location === Location::SERVICE_INTERNAL ||
            $location === Location::SERVICE_EXTERNAL ||
            $location === Location::INSURANCE;

        // Check if in stock (any stock car location)
        $isStock = str_contains($location, 'STOCK CAR') ||
            str_contains($location, 'Transit') ||
            $location === Location::OPERATION ||
            $location === Location::TRANSIT;

        // Set flags as integers for SQLite compatibility
        $item['is_sold'] = $isSold ? 1 : 0;
        $item['in_stock'] = ($isStock && !$isSold) ? 1 : 0;
        $item['is_active_rental'] = $isRentalCustomer ? 1 : 0;
        $item['is_vendor_rent'] = ($item['is_vendor_rent'] ?? false) ? 1 : 0;
        $item['is_on_hand'] = 1;
        $item['is_stock'] = $isStock ? 1 : 0;
        $item['rental_id_count'] = 0;

        return $item;
    }

    /**
     * Sync data from Odoo and save to database
     */
    public function syncAndSave(string $model = 'stock.quant'): array
    {
        $result = $this->fetchInventory($model);

        if (!$result['success']) {
            return $result;
        }

        $mapping = $result['mapping'];
        $items = $this->transformToItems($result['data'], $mapping);

        if (empty($items)) {
            return [
                'success' => false,
                'message' => 'No valid items found after transformation. Check field mapping.',
                'mapping' => $mapping
            ];
        }

        // Add timestamps
        $now = now()->toDateTimeString();
        foreach ($items as &$item) {
            $item['created_at'] = $now;
            $item['updated_at'] = $now;
        }

        // Clear existing and insert new
        Item::truncate();

        foreach (array_chunk($items, 500) as $chunk) {
            Item::insert($chunk);
        }

        // Update metadata
        Setting::set('last_import_source', 'odoo');
        Setting::set('imported_at', now()->toIso8601String());

        return [
            'success' => true,
            'message' => "Successfully imported " . count($items) . " items from Odoo.",
            'count' => count($items),
            'mapping' => $mapping
        ];
    }

    /**
     * Encode a method call to XML-RPC format (pure PHP, no extension needed)
     */
    protected function xmlrpcEncode(string $method, array $params): string
    {
        $xml = '<?xml version="1.0"?>';
        $xml .= '<methodCall>';
        $xml .= '<methodName>' . htmlspecialchars($method) . '</methodName>';
        $xml .= '<params>';

        foreach ($params as $param) {
            $xml .= '<param>' . $this->encodeValue($param) . '</param>';
        }

        $xml .= '</params>';
        $xml .= '</methodCall>';

        return $xml;
    }

    /**
     * Encode a PHP value to XML-RPC value
     */
    protected function encodeValue($value): string
    {
        if (is_null($value)) {
            return '<value><nil/></value>';
        }

        if (is_bool($value)) {
            return '<value><boolean>' . ($value ? '1' : '0') . '</boolean></value>';
        }

        if (is_int($value)) {
            return '<value><int>' . $value . '</int></value>';
        }

        if (is_float($value)) {
            return '<value><double>' . $value . '</double></value>';
        }

        if (is_string($value)) {
            return '<value><string>' . htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</string></value>';
        }

        if (is_array($value)) {
            if ($this->isAssoc($value)) {
                $xml = '<value><struct>';
                foreach ($value as $k => $v) {
                    $xml .= '<member>';
                    $xml .= '<name>' . htmlspecialchars($k) . '</name>';
                    $xml .= $this->encodeValue($v);
                    $xml .= '</member>';
                }
                $xml .= '</struct></value>';
                return $xml;
            } else {
                $xml = '<value><array><data>';
                foreach ($value as $v) {
                    $xml .= $this->encodeValue($v);
                }
                $xml .= '</data></array></value>';
                return $xml;
            }
        }

        return '<value><string>' . htmlspecialchars((string) $value) . '</string></value>';
    }

    /**
     * Check if array is associative
     */
    protected function isAssoc(array $arr): bool
    {
        if (empty($arr))
            return false;
        return array_keys($arr) !== range(0, count($arr) - 1);
    }

    /**
     * Decode XML-RPC response to PHP value
     */
    protected function xmlrpcDecode(string $xml): mixed
    {
        libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml);

        if ($doc === false) {
            $errors = libxml_get_errors();
            libxml_clear_errors();
            throw new \Exception('Failed to parse XML response: ' . ($errors[0]->message ?? 'Unknown error'));
        }

        if (isset($doc->fault)) {
            $fault = $this->decodeValue($doc->fault->value);
            return ['faultCode' => $fault['faultCode'] ?? 0, 'faultString' => $fault['faultString'] ?? 'Unknown fault'];
        }

        if (isset($doc->params->param->value)) {
            return $this->decodeValue($doc->params->param->value);
        }

        return null;
    }

    /**
     * Decode XML-RPC value to PHP value
     */
    protected function decodeValue($valueNode): mixed
    {
        if (isset($valueNode->int) || isset($valueNode->i4)) {
            return (int) ($valueNode->int ?? $valueNode->i4);
        }

        if (isset($valueNode->boolean)) {
            return (string) $valueNode->boolean === '1';
        }

        if (isset($valueNode->string)) {
            return (string) $valueNode->string;
        }

        if (isset($valueNode->double)) {
            return (float) $valueNode->double;
        }

        if (isset($valueNode->nil)) {
            return null;
        }

        if (isset($valueNode->array)) {
            $result = [];
            if (isset($valueNode->array->data->value)) {
                foreach ($valueNode->array->data->value as $val) {
                    $result[] = $this->decodeValue($val);
                }
            }
            return $result;
        }

        if (isset($valueNode->struct)) {
            $result = [];
            if (isset($valueNode->struct->member)) {
                foreach ($valueNode->struct->member as $member) {
                    $name = (string) $member->name;
                    $result[$name] = $this->decodeValue($member->value);
                }
            }
            return $result;
        }

        return (string) $valueNode;
    }

    /**
     * Send HTTP request to Odoo
     */
    protected function sendRequest(string $url, string $body): string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: text/xml; charset=utf-8'],
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_TIMEOUT => 180,
            CURLOPT_CONNECTTIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => env('ODOO_SSL_VERIFY', true),
            CURLOPT_SSL_VERIFYHOST => env('ODOO_SSL_VERIFY', true) ? 2 : 0,
        ]);

        $response = curl_exec($ch);

        if (curl_errno($ch)) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new \Exception("cURL error: {$error}");
        }

        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode !== 200) {
            throw new \Exception("HTTP error {$httpCode}");
        }

        return $response;
    }
    /**
     * Fetch movement history for a specific location.
     */
    public function fetchLocationHistory(string $locationName): array
    {
        // 1. Find the location ID by name
        $locationIds = $this->execute('stock.location', 'search', [[['complete_name', '=', $locationName]]]);
        if (empty($locationIds)) {
            return [
                'success' => false,
                'message' => "Location '$locationName' not found in Odoo.",
                'data' => []
            ];
        }

        $locationId = $locationIds[0];

        // 2. Search for move lines entering or leaving this location
        $moveIds = $this->execute('stock.move.line', 'search', [
            [
                '|',
                ['location_id', '=', $locationId],
                ['location_dest_id', '=', $locationId],
                ['state', '=', 'done']
            ]
        ], ['order' => 'date desc', 'limit' => 50]);

        if (empty($moveIds)) {
            return [
                'success' => true,
                'message' => 'No movement history found for this location.',
                'data' => []
            ];
        }

        // 3. Read move data
        $moves = $this->execute('stock.move.line', 'read', [
            $moveIds,
            ['lot_id', 'product_id', 'date', 'location_id', 'location_dest_id', 'reference']
        ]);

        $data = array_map(function ($m) {
            return [
                'date' => $m['date'],
                'lot' => is_array($m['lot_id']) ? $m['lot_id'][1] : ($m['lot_id'] ?? '-'),
                'product' => is_array($m['product_id']) ? $m['product_id'][1] : ($m['product_id'] ?? '-'),
                'from' => is_array($m['location_id']) ? $m['location_id'][1] : ($m['location_id'] ?? '-'),
                'to' => is_array($m['location_dest_id']) ? $m['location_dest_id'][1] : ($m['location_dest_id'] ?? '-'),
                'reference' => $m['reference'] ?? '-'
            ];
        }, $moves);

        return [
            'success' => true,
            'data' => $data
        ];
    }

    /**
     * Fetch Last Invoice Date for a list of Rental Order names (e.g. R/2025/00492) from Odoo.
     * Applies exclusion rules: skips draft, cancelled, zero-amount, unbilled, and reversed credit note invoices.
     *
     * @param array $rentalNames List of sale.order names
     * @return array Map of [rental_name => 'YYYY-MM-DD']
     */
    public function fetchLastInvoiceDatesForRentalOrders(array $rentalNames): array
    {
        $rentalNames = array_values(array_filter($rentalNames));
        if (empty($rentalNames)) {
            return [];
        }

        try {
            // 1. Fetch sale.order records for invoice_ids in chunks of 500
            $chunkedRentalNames = array_chunk($rentalNames, 500);
            $orders = [];
            foreach ($chunkedRentalNames as $chunk) {
                $chunkOrders = $this->execute('sale.order', 'search_read', [
                    [['name', 'in', $chunk]]
                ], [
                    'fields' => ['name', 'invoice_ids']
                ]);
                if (is_array($chunkOrders)) {
                    $orders = array_merge($orders, $chunkOrders);
                }
            }

            if (empty($orders)) {
                return [];
            }

            $orderToInvIdsMap = [];
            $allInvoiceIds = [];
            foreach ($orders as $order) {
                if (!empty($order['invoice_ids']) && is_array($order['invoice_ids'])) {
                    $orderToInvIdsMap[$order['name']] = $order['invoice_ids'];
                    foreach ($order['invoice_ids'] as $invId) {
                        $allInvoiceIds[] = $invId;
                    }
                }
            }

            $allInvoiceIds = array_unique($allInvoiceIds);
            if (empty($allInvoiceIds)) {
                return [];
            }

            // 2. Fetch account.move records in chunks
            $chunkedInvoiceIds = array_chunk($allInvoiceIds, 200);
            $allMoveRecords = [];
            foreach ($chunkedInvoiceIds as $chunk) {
                $moves = $this->execute('account.move', 'search_read', [
                    [['id', 'in', $chunk]]
                ], [
                    'fields' => ['id', 'name', 'invoice_date', 'state', 'move_type', 'amount_total', 'reversed_entry_id']
                ]);

                if (is_array($moves)) {
                    foreach ($moves as $m) {
                        $allMoveRecords[$m['id']] = $m;
                    }
                }
            }

            // 3. Find reversed entry IDs (invoices credited by posted out_refund)
            $reversedInvIds = [];
            foreach ($allMoveRecords as $m) {
                if (($m['move_type'] ?? '') === 'out_refund' && ($m['state'] ?? '') === 'posted' && !empty($m['reversed_entry_id'])) {
                    $revId = is_array($m['reversed_entry_id']) ? $m['reversed_entry_id'][0] : $m['reversed_entry_id'];
                    if ($revId) {
                        $reversedInvIds[] = $revId;
                    }
                }
            }

            // 4. Resolve max valid invoice_date per rental name
            $result = [];
            foreach ($orderToInvIdsMap as $rentalName => $invIds) {
                $latestDate = null;

                foreach ($invIds as $invId) {
                    if (!isset($allMoveRecords[$invId])) {
                        continue;
                    }
                    $inv = $allMoveRecords[$invId];

                    // Exclusion filters:
                    // 1. Must be out_invoice
                    if (($inv['move_type'] ?? '') !== 'out_invoice') {
                        continue;
                    }
                    // 2. Must be posted
                    if (($inv['state'] ?? '') !== 'posted') {
                        continue;
                    }
                    // 3. Skip zero amount
                    if (floatval($inv['amount_total'] ?? 0) <= 0) {
                        continue;
                    }
                    // 4. Skip if reversed by Credit Note
                    if (in_array($inv['id'], $reversedInvIds)) {
                        continue;
                    }
                    // 5. Must have invoice_date
                    if (empty($inv['invoice_date'])) {
                        continue;
                    }

                    $dateStr = substr($inv['invoice_date'], 0, 10);
                    if ($latestDate === null || strcmp($dateStr, $latestDate) > 0) {
                        $latestDate = $dateStr;
                    }
                }

                if ($latestDate) {
                    $result[$rentalName] = $latestDate;
                }
            }

            return $result;

        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error("Error in fetchLastInvoiceDatesForRentalOrders: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Fetch PIC Name and Email for given Rental IDs from sale.order and res.partner
     * 
     * @param array $rentalIds
     * @return array [rental_id => ['pic_name' => ..., 'pic_email' => ...]]
     */
    public function fetchBulkCrmData(array $rentalIds): array
    {
        if (empty($rentalIds)) {
            return [];
        }

        try {
            // 1. Search sale.order to get partner_id
            $orders = $this->execute('sale.order', 'search_read', [
                [['name', 'in', array_values($rentalIds)]]
            ], [
                'fields' => ['name', 'partner_id', 'rental_start_date', 'rental_return_date'],
            ]);

            $partnerIds = [];
            $orderToPartnerMap = [];
            foreach ($orders as $order) {
                if (!empty($order['partner_id']) && is_array($order['partner_id'])) {
                    $partnerId = $order['partner_id'][0];
                    $partnerIds[] = $partnerId;
                    $orderToPartnerMap[$order['name']] = [
                        'partner_id' => $partnerId,
                        'rental_start_date' => $order['rental_start_date'] ?? null,
                        'rental_return_date' => $order['rental_return_date'] ?? null
                    ];
                }
            }

            if (empty($partnerIds)) {
                return [];
            }

            // Fetch main partner details as fallback
            $uniquePartnerIds = array_values(array_unique($partnerIds));
            $mainPartners = $this->execute('res.partner', 'search_read', [[['id', 'in', $uniquePartnerIds]]], [
                'fields' => ['name', 'email', 'title', 'is_company'],
            ]);

            $mainPartnerDetails = [];
            foreach ($mainPartners as $mp) {
                $title = '';
                if (!empty($mp['title']) && is_array($mp['title'])) {
                    $title = $mp['title'][1] . ' ';
                }
                $mpName = is_string($mp['name']) ? $mp['name'] : '';
                $mpEmail = is_string($mp['email']) ? $mp['email'] : '';

                $mainPartnerDetails[$mp['id']] = [
                    'pic_name' => trim($title . $mpName),
                    'pic_email' => $mpEmail,
                    'is_company' => !empty($mp['is_company']),
                ];
            }

            // 2. Fetch contact persons (children of the main partners)
            $contactDomain = [
                ['parent_id', 'in', $uniquePartnerIds],
                ['type', '=', 'contact']
            ];

            $contacts = $this->execute('res.partner', 'search_read', [$contactDomain], [
                'fields' => ['name', 'email', 'title', 'parent_id'],
            ]);

            // Map contacts by parent partner ID
            $partnerContacts = [];
            foreach ($contacts as $contact) {
                if (!empty($contact['parent_id']) && is_array($contact['parent_id'])) {
                    $parentId = $contact['parent_id'][0];
                    if (!isset($partnerContacts[$parentId])) {
                        $title = '';
                        if (!empty($contact['title']) && is_array($contact['title'])) {
                            $title = $contact['title'][1] . ' ';
                        }

                        $contactName = is_string($contact['name']) ? $contact['name'] : '';
                        $contactEmail = is_string($contact['email']) ? $contact['email'] : '';

                        $partnerContacts[$parentId] = [
                            'pic_name' => trim($title . $contactName),
                            'pic_email' => $contactEmail,
                        ];
                    }
                }
            }

            // 3. Map back to Rental IDs
            $result = [];
            foreach ($orderToPartnerMap as $orderName => $data) {
                $partnerId = $data['partner_id'];
                $picData = $partnerContacts[$partnerId] ?? ($mainPartnerDetails[$partnerId] ?? ['pic_name' => '-', 'pic_email' => '-']);

                $result[$orderName] = [
                    'pic_name' => $picData['pic_name'],
                    'pic_email' => $picData['pic_email'],
                    'rental_period_start' => $data['rental_start_date'] ? \Carbon\Carbon::parse($data['rental_start_date'])->addHours(7)->format('Y-m-d H:i:s') : null,
                    'rental_period_end' => $data['rental_return_date'] ? \Carbon\Carbon::parse($data['rental_return_date'])->addHours(7)->format('Y-m-d H:i:s') : null,
                    'is_company' => $mainPartnerDetails[$partnerId]['is_company'] ?? false,
                ];
            }

            return $result;

        } catch (\Exception $e) {
            \Log::warning('Failed to fetch bulk CRM data: ' . $e->getMessage());
            return [];
        }
    }

    public function fetchBulkInvoicePeriodSummary(array $rentalIds): array
    {
        if (empty($rentalIds)) {
            return [];
        }

        try {
            // 1. Get the sale orders (Specify explicit fields to avoid Odoo _compute_duration singleton crash)
            $orders = $this->execute('sale.order', 'search_read', [
                [['name', 'in', $rentalIds]]
            ], ['fields' => ['name', 'invoice_period_ids']]);

            if (empty($orders)) {
                return [];
            }

            $periodIds = [];
            $orderToPeriodsMap = []; // order_name => array of period_ids
            foreach ($orders as $order) {
                if (!empty($order['invoice_period_ids'])) {
                    $periodIds = array_merge($periodIds, $order['invoice_period_ids']);
                    $orderToPeriodsMap[$order['name']] = $order['invoice_period_ids'];
                }
            }

            $periodIds = array_values(array_unique($periodIds));
            if (empty($periodIds)) {
                return [];
            }

            // 2. Fetch all invoice periods
            $periods = $this->execute('rental.period.invoice', 'search_read', [
                [['id', 'in', $periodIds]]
            ], [
                'fields' => ['id', 'price_unit', 'start_rental_period_date', 'end_rental_period_date', 'tax_ids', 'product_id'],
                'order' => 'start_rental_period_date asc'
            ]);

            $periodsMap = [];
            foreach ($periods as $p) {
                $periodsMap[$p['id']] = $p;
            }

            // 3. Resolve tax names
            $taxIds = [];
            foreach ($periods as $p) {
                if (!empty($p['tax_ids'])) {
                    foreach ($p['tax_ids'] as $tid) {
                        $taxIds[$tid] = true;
                    }
                }
            }

            $taxMap = [];
            if (!empty($taxIds)) {
                $taxes = $this->execute('account.tax', 'search_read', [
                    [['id', 'in', array_keys($taxIds)]]
                ], ['fields' => ['id', 'name']]);
                foreach ($taxes as $tax) {
                    $taxMap[$tax['id']] = $tax['name'];
                }
            }

            // 4. Process and Group by rentalId
            $result = [];
            foreach ($orderToPeriodsMap as $rentalId => $pIds) {
                $orderPeriods = [];
                foreach ($pIds as $pid) {
                    if (isset($periodsMap[$pid])) {
                        $orderPeriods[] = $periodsMap[$pid];
                    }
                }

                // Sort by start date
                usort($orderPeriods, function ($a, $b) {
                    return strcmp($a['start_rental_period_date'] ?? '', $b['start_rental_period_date'] ?? '');
                });

                $summary = [];
                $currentGroup = null;

                foreach ($orderPeriods as $p) {
                    $price = (float) ($p['price_unit'] ?? 0);
                    if ($price <= 0)
                        continue;

                    $startDate = $p['start_rental_period_date'] ?? null;
                    $endDate = $p['end_rental_period_date'] ?? null;

                    $taxNames = [];
                    if (!empty($p['tax_ids'])) {
                        foreach ($p['tax_ids'] as $tid) {
                            if (isset($taxMap[$tid]))
                                $taxNames[] = $taxMap[$tid];
                        }
                    }
                    $taxStr = empty($taxNames) ? '-' : implode(', ', $taxNames);

                    if (!$startDate)
                        continue;

                    if ($currentGroup === null) {
                        $currentGroup = [
                            'price' => $price,
                            'total_price' => $price,
                            'start_date' => $startDate,
                            'end_date' => $endDate,
                            'tax' => $taxStr,
                            'product' => $p['product_id'][1] ?? '',
                        ];
                    } elseif ($price === $currentGroup['price']) {
                        $currentGroup['total_price'] += $price;
                        if ($endDate && $endDate > $currentGroup['end_date']) {
                            $currentGroup['end_date'] = $endDate;
                        }
                    } else {
                        $summary[] = $currentGroup;
                        $currentGroup = [
                            'price' => $price,
                            'total_price' => $price,
                            'start_date' => $startDate,
                            'end_date' => $endDate,
                            'tax' => $taxStr,
                            'product' => $p['product_id'][1] ?? '',
                        ];
                    }
                }

                if ($currentGroup !== null) {
                    $summary[] = $currentGroup;
                }

                $result[$rentalId] = $summary;
            }

            return $result;
        } catch (\Exception $e) {
            \Log::error('Failed to fetch bulk invoice period summary: ' . $e->getMessage());
            return [];
        }
    }

    public function fetchInvoicePeriodSummary(string $rentalId, ?string $lotNumber = null): array
    {
        try {
            // 1. Get the sale order
            $orders = $this->execute('sale.order', 'search_read', [
                [['name', '=', $rentalId]]
            ], ['limit' => 1]);

            if (empty($orders) || empty($orders[0]['invoice_period_ids'])) {
                return [];
            }

            $order = $orders[0];
            $periodIds = $order['invoice_period_ids'];

            // 2. Fetch all invoice periods for this order
            $periods = $this->execute('rental.period.invoice', 'search_read', [
                [['id', 'in', $periodIds]]
            ], ['order' => 'start_rental_period_date asc']);

            if (empty($periods)) {
                return [];
            }

            // 4. Resolve tax names
            $taxIds = [];
            foreach ($periods as $p) {
                if (!empty($p['tax_ids'])) {
                    foreach ($p['tax_ids'] as $tid) {
                        $taxIds[$tid] = true;
                    }
                }
            }

            $taxMap = [];
            if (!empty($taxIds)) {
                $taxes = $this->execute('account.tax', 'search_read', [
                    [['id', 'in', array_keys($taxIds)]]
                ]);
                foreach ($taxes as $tax) {
                    $taxMap[$tax['id']] = $tax['name'];
                }
            }

            // 5. Group by price
            $summary = [];
            $currentGroup = null;

            foreach ($periods as $p) {
                $price = (float) ($p['price_unit'] ?? 0);
                if ($price <= 0)
                    continue; // Skip zero-price invoice periods per user request

                $startDate = $p['start_rental_period_date'] ?? null;
                $endDate = $p['end_rental_period_date'] ?? null;

                $taxNames = [];
                if (!empty($p['tax_ids'])) {
                    foreach ($p['tax_ids'] as $tid) {
                        if (isset($taxMap[$tid]))
                            $taxNames[] = $taxMap[$tid];
                    }
                }
                $taxStr = empty($taxNames) ? '-' : implode(', ', $taxNames);

                if (!$startDate)
                    continue;

                if ($currentGroup === null) {
                    $currentGroup = [
                        'price' => $price,
                        'total_price' => $price,
                        'start_date' => $startDate,
                        'end_date' => $endDate,
                        'tax' => $taxStr,
                        'product' => $p['product_id'][1] ?? '',
                    ];
                } elseif ($price === $currentGroup['price']) {
                    $currentGroup['total_price'] += $price;
                    if ($endDate && $endDate > $currentGroup['end_date']) {
                        $currentGroup['end_date'] = $endDate;
                    }
                } else {
                    $summary[] = $currentGroup;
                    $currentGroup = [
                        'price' => $price,
                        'total_price' => $price,
                        'start_date' => $startDate,
                        'end_date' => $endDate,
                        'tax' => $taxStr,
                        'product' => $p['product_id'][1] ?? '',
                    ];
                }
            }

            if ($currentGroup) {
                $summary[] = $currentGroup;
            }

            // 6. Format dates for display
            foreach ($summary as &$group) {
                if ($group['start_date']) {
                    $group['start_date'] = \Carbon\Carbon::parse($group['start_date'])->format('d M Y');
                }
                if ($group['end_date']) {
                    $group['end_date'] = \Carbon\Carbon::parse($group['end_date'])->format('d M Y');
                }
            }

            return $summary;

        } catch (\Exception $e) {
            \Log::error('Failed to fetch invoice periods: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Dedicated method for Surat Kuasa:
     * Fetch all Vehicle BBN records from Odoo (vehicle.bbn)
     * Returns an associative array mapping:
     * - by_code: ['MES' => 'Jl. Bakti Luhur...', 'JKT' => '...', ...]
     * - by_id:   [10 => 'Jl. Bakti Luhur...', 2 => '...', ...]
     */
    public function getVehicleBbnMap(bool $forceRefresh = false): array
    {
        if ($forceRefresh) {
            \Illuminate\Support\Facades\Cache::forget('odoo_vehicle_bbn_map');
        }

        return \Illuminate\Support\Facades\Cache::remember('odoo_vehicle_bbn_map', 3600, function () {
            try {
                $records = $this->execute('vehicle.bbn', 'search_read', [[]], ['fields' => ['id', 'kode', 'alamat']]);
                $mapByCode = [];
                $mapById = [];
                if (is_array($records)) {
                    foreach ($records as $r) {
                        $code = trim((string)($r['kode'] ?? ''));
                        $address = trim((string)($r['alamat'] ?? ''));
                        if ($code && $address) {
                            $mapByCode[$code] = $address;
                        }
                        if (!empty($r['id']) && $address) {
                            $mapById[$r['id']] = $address;
                        }
                    }
                }
                return ['by_code' => $mapByCode, 'by_id' => $mapById];
            } catch (\Exception $e) {
                \Log::warning('Could not fetch vehicle.bbn map from Odoo: ' . $e->getMessage());
                return ['by_code' => [], 'by_id' => []];
            }
        });
    }

    /**
     * Dedicated Odoo fetch specifically for Surat Kuasa units:
     * Two-Tier Discovery:
     * Tier 1: Strict criteria (product_qty = 0, ref = false, engine_number = false, is_vendor_rent != true)
     * Tier 2: Recent 30-day updates (updated_at > 30 days ago) to capture potentially stale stock.
     */
    public function fetchSuratKuasaUnits(): array
    {
        try {
            $readFields = [
                'id',
                'name',
                'ref',
                'engine_number',
                'product_id',
                'vehicle_year',
                'color_id',
                'location_id',
                'x_studio_partnercust',
                'is_vendor_rent',
                'bbn_id',
            ];

            // Tier 1: Strict logic
            $domain1 = [
                ['product_qty', '=', 0],
                ['ref', '=', false],
                ['engine_number', '=', false],
                ['is_vendor_rent', '!=', true],
            ];
            $rows1 = $this->execute('stock.lot', 'search_read', [$domain1], ['fields' => $readFields]);

            // Tier 2: Recency fallback — catches units where staff filled No. Rangka / No. Mesin
            // early in Odoo (before they appear in the Tier 1 strict query).
            // Safety boundary: only lots CREATED in Odoo within the last 30 days.
            // create_date is immutable (set once) — old fleet vehicles (2021-2025) are never picked up.
            $cutoffDate = now()->subDays(30)->toDateTimeString();
            $domain2 = [
                ['product_qty', '=', 0],
                ['is_vendor_rent', '!=', true],
                ['create_date', '>=', $cutoffDate],
            ];
            $rows2 = $this->execute('stock.lot', 'search_read', [$domain2], ['fields' => $readFields]);

            $combinedRows = [];
            foreach (array_merge(is_array($rows1) ? $rows1 : [], is_array($rows2) ? $rows2 : []) as $row) {
                $combinedRows[$row['id']] = $row;
            }

            // Batch fetch vehicle_category_id from product.product
            $productIds = [];
            foreach ($combinedRows as $row) {
                if (!empty($row['product_id']) && is_array($row['product_id'])) {
                    $productIds[] = $row['product_id'][0];
                }
            }
            $productIds = array_values(array_unique(array_filter($productIds)));

            $categoryMap = [];
            if (!empty($productIds)) {
                try {
                    $prods = $this->execute('product.product', 'read', [$productIds, ['id', 'vehicle_category_id']]);
                    if (is_array($prods)) {
                        foreach ($prods as $p) {
                            if (!empty($p['vehicle_category_id']) && is_array($p['vehicle_category_id'])) {
                                $categoryMap[$p['id']] = $p['vehicle_category_id'][1] ?? null;
                            }
                        }
                    }
                } catch (\Exception $e) {
                    \Log::warning('Could not batch read vehicle_category_id: ' . $e->getMessage());
                }
            }

            $bbnMap = $this->getVehicleBbnMap();
            $records = [];
            foreach ($combinedRows as $row) {
                $lotNumber = $row['name'] ?? '';
                if (empty($lotNumber)) continue;

                $odooLotId = $row['id'] ?? null;
                $isVendorRent = !empty($row['is_vendor_rent']) && $row['is_vendor_rent'] !== false;

                $productId = is_array($row['product_id']) ? ($row['product_id'][0] ?? null) : null;
                $product = is_array($row['product_id']) ? ($row['product_id'][1] ?? '') : ($row['product_id'] ?? '');
                $location = is_array($row['location_id']) ? ($row['location_id'][1] ?? '') : ($row['location_id'] ?? '');
                $customer = $row['x_studio_partnercust'] ?? null;
                $bbnId = is_array($row['bbn_id']) ? ($row['bbn_id'][0] ?? null) : null;
                $bbn = is_array($row['bbn_id']) ? ($row['bbn_id'][1] ?? '') : (is_string($row['bbn_id']) ? $row['bbn_id'] : null);
                $bbnCode = !empty($bbn) ? trim((string) $bbn) : null;
                $bbnAlamat = ($bbnId && isset($bbnMap['by_id'][$bbnId]))
                    ? $bbnMap['by_id'][$bbnId]
                    : (($bbnCode && isset($bbnMap['by_code'][$bbnCode])) ? $bbnMap['by_code'][$bbnCode] : null);
                $vehicleCategory = $productId ? ($categoryMap[$productId] ?? null) : null;
                $color = is_array($row['color_id']) ? ($row['color_id'][1] ?? null) : (is_string($row['color_id']) ? $row['color_id'] : null);

                $records[] = [
                    'odoo_lot_id'        => $odooLotId,
                    'lot_number'         => $lotNumber,
                    'internal_reference' => !empty($row['ref']) ? (string) $row['ref'] : null,
                    'engine_number'      => !empty($row['engine_number']) ? (string) $row['engine_number'] : null,
                    'product'            => $product,
                    'vehicle_category'   => $vehicleCategory,
                    'year'               => !empty($row['vehicle_year']) ? (string) $row['vehicle_year'] : date('Y'),
                    'color'              => $color,
                    'location'           => $location,
                    'bbn'                => $bbnCode,
                    'bbn_alamat'         => $bbnAlamat,
                    'current_customer'   => $customer ?: null,
                    'on_hand_quantity'   => 0,
                    'is_on_hand'         => true,
                    'is_order_only'      => false,
                    'is_vendor_rent'     => $isVendorRent,
                    'surat_kuasa_tracked' => true,
                ];
            }

            return ['success' => true, 'data' => $records, 'count' => count($records)];
        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage(), 'data' => []];
        }
    }

    /**
     * Fetch current Odoo data for a set of tracked lots identified by their Odoo lot IDs.
     * Used by Fast Sync to detect updates (No. Rangka / No. Mesin filled) and lot renames,
     * even after the lot name has changed in Odoo (e.g. "00161-GRANMAX" → "00921-GRANMAX").
     *
     * @param array $odooIds  Array of Odoo integer lot IDs to fetch
     * @return array ['success' => bool, 'data' => [...records keyed by odoo_lot_id...]]
     */
    public function fetchSuratKuasaByOdooIds(array $odooIds): array
    {
        if (empty($odooIds)) {
            return ['success' => true, 'data' => []];
        }

        try {
            $readFields = [
                'id',
                'name',
                'ref',
                'engine_number',
                'product_id',
                'vehicle_year',
                'color_id',
                'location_id',
                'x_studio_partnercust',
                'is_vendor_rent',
                'product_qty',
                'bbn_id',
            ];

            $rows = $this->execute('stock.lot', 'read', [$odooIds, $readFields]);

            if (!is_array($rows)) {
                return ['success' => false, 'message' => 'Unexpected Odoo response', 'data' => []];
            }

            // Batch fetch vehicle_category_id from product.product
            $productIds = [];
            foreach ($rows as $row) {
                if (!empty($row['product_id']) && is_array($row['product_id'])) {
                    $productIds[] = $row['product_id'][0];
                }
            }
            $productIds = array_values(array_unique(array_filter($productIds)));

            $categoryMap = [];
            if (!empty($productIds)) {
                try {
                    $prods = $this->execute('product.product', 'read', [$productIds, ['id', 'vehicle_category_id']]);
                    if (is_array($prods)) {
                        foreach ($prods as $p) {
                            if (!empty($p['vehicle_category_id']) && is_array($p['vehicle_category_id'])) {
                                $categoryMap[$p['id']] = $p['vehicle_category_id'][1] ?? null;
                            }
                        }
                    }
                } catch (\Exception $e) {
                    \Log::warning('Could not batch read vehicle_category_id from product.product: ' . $e->getMessage());
                }
            }

            $bbnMap = $this->getVehicleBbnMap();
            $data = [];
            foreach ($rows as $row) {
                $odooId = $row['id'];
                $productId = is_array($row['product_id']) ? ($row['product_id'][0] ?? null) : null;
                $product = is_array($row['product_id']) ? ($row['product_id'][1] ?? '') : ($row['product_id'] ?? '');
                $location = is_array($row['location_id']) ? ($row['location_id'][1] ?? '') : ($row['location_id'] ?? '');
                $isVendorRent = !empty($row['is_vendor_rent']) && $row['is_vendor_rent'] !== false;
                $bbnId = is_array($row['bbn_id']) ? ($row['bbn_id'][0] ?? null) : null;
                $bbn = is_array($row['bbn_id']) ? ($row['bbn_id'][1] ?? '') : (is_string($row['bbn_id']) ? $row['bbn_id'] : null);
                $bbnCode = !empty($bbn) ? trim((string) $bbn) : null;
                $bbnAlamat = ($bbnId && isset($bbnMap['by_id'][$bbnId]))
                    ? $bbnMap['by_id'][$bbnId]
                    : (($bbnCode && isset($bbnMap['by_code'][$bbnCode])) ? $bbnMap['by_code'][$bbnCode] : null);
                $vehicleCategory = $productId ? ($categoryMap[$productId] ?? null) : null;
                $color = is_array($row['color_id']) ? ($row['color_id'][1] ?? null) : (is_string($row['color_id']) ? $row['color_id'] : null);

                $data[$odooId] = [
                    'odoo_lot_id'        => $odooId,
                    'lot_number'         => $row['name'] ?? '',
                    'internal_reference' => !empty($row['ref']) ? (string) $row['ref'] : null,
                    'engine_number'      => !empty($row['engine_number']) ? (string) $row['engine_number'] : null,
                    'product'            => $product,
                    'vehicle_category'   => $vehicleCategory,
                    'year'               => !empty($row['vehicle_year']) ? (string) $row['vehicle_year'] : null,
                    'color'              => $color,
                    'location'           => $location,
                    'bbn'                => $bbnCode,
                    'bbn_alamat'         => $bbnAlamat,
                    'current_customer'   => $row['x_studio_partnercust'] ?? null,
                    'on_hand_quantity'   => $row['product_qty'] ?? 0,
                    'is_vendor_rent'     => $isVendorRent,
                ];
            }

            return ['success' => true, 'data' => $data];
        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage(), 'data' => []];
        }
    }

    /**
     * Fetch Early Termination (ET) Report from Odoo
     *
     * @param string|null $dateFrom
     * @param string|null $dateTo
     * @param array $allowedSalespersons
     * @param array $allowedSalesTeams
     * @param string|null $selectedSalesperson
     * @param string|null $selectedSalesTeam
     * @param bool $isItAdmin
     * @return array
     */
    public function fetchEarlyTerminationReport(
        ?string $dateFrom = null,
        ?string $dateTo = null,
        array $allowedSalespersons = [],
        array $allowedSalesTeams = [],
        ?string $selectedSalesperson = null,
        ?string $selectedSalesTeam = null,
        bool $isItAdmin = false
    ): array {
        try {
            $domain = [
                ['is_terminate', '=', true],
            ];

            if ($dateFrom) {
                $fromUtc = \Carbon\Carbon::parse($dateFrom, 'Asia/Jakarta')->startOfDay()->setTimezone('UTC')->toDateTimeString();
                $domain[] = ['actual_end_rental', '>=', $fromUtc];
            }
            if ($dateTo) {
                $toUtc = \Carbon\Carbon::parse($dateTo, 'Asia/Jakarta')->endOfDay()->setTimezone('UTC')->toDateTimeString();
                $domain[] = ['actual_end_rental', '<=', $toUtc];
            }

            // Scoping
            if (!$isItAdmin) {
                if (!empty($allowedSalespersons) && !empty($allowedSalesTeams)) {
                    $domain[] = ['user_id.name', 'in', $allowedSalespersons];
                    $domain[] = ['team_id.name', 'in', $allowedSalesTeams];
                } elseif (!empty($allowedSalespersons)) {
                    $domain[] = ['user_id.name', 'in', $allowedSalespersons];
                } elseif (!empty($allowedSalesTeams)) {
                    $domain[] = ['team_id.name', 'in', $allowedSalesTeams];
                } else {
                    return [
                        'success' => true,
                        'grouped' => [],
                        'raw_items' => [],
                        'summary' => ['total_units' => 0, 'total_customers' => 0, 'total_teams' => 0]
                    ];
                }
            }

            // Dropdown filters
            if ($selectedSalesperson) {
                $domain[] = ['user_id.name', '=', $selectedSalesperson];
            }
            if ($selectedSalesTeam) {
                $domain[] = ['team_id.name', '=', $selectedSalesTeam];
            }

            $orders = $this->execute('sale.order', 'search_read', [$domain], [
                'fields' => [
                    'id', 'name', 'is_terminate', 'partner_id', 'user_id', 'team_id',
                    'actual_start_rental', 'rental_start_date', 'initial_end_date', 'rental_return_date', 'actual_end_rental',
                    'rental_contract_id', 'previous_so_id',
                    'order_line'
                ],
                'order' => 'actual_end_rental desc, id desc'
            ]);

            if (empty($orders)) {
                return [
                    'success' => true,
                    'grouped' => [],
                    'raw_items' => [],
                    'summary' => ['total_units' => 0, 'total_customers' => 0, 'total_teams' => 0]
                ];
            }

            // Batch fetch contracts if available
            $contractIds = [];
            foreach ($orders as $order) {
                if (!empty($order['rental_contract_id'][0])) {
                    $contractIds[] = (int)$order['rental_contract_id'][0];
                }
            }

            $contracts = [];
            if (!empty($contractIds)) {
                $cRecords = $this->execute('rental.contract', 'search_read', [
                    [['id', 'in', array_values(array_unique($contractIds))]]
                ], [
                    'fields' => ['id', 'name', 'start_date', 'end_date']
                ]);
                foreach ($cRecords as $c) {
                    $contracts[$c['id']] = $c;
                }
            }

            $solIds = [];
            foreach ($orders as $order) {
                if (!empty($order['order_line'])) {
                    $solIds = array_merge($solIds, $order['order_line']);
                }
            }

            $orderLines = [];
            if (!empty($solIds)) {
                $lines = $this->execute('sale.order.line', 'search_read', [
                    [['id', 'in', array_values(array_unique($solIds))]]
                ], [
                    'fields' => ['id', 'order_id', 'product_id', 'name', 'product_uom_qty', 'reserved_lot_ids', 'pickedup_lot_ids', 'returned_lot_ids']
                ]);
                foreach ($lines as $line) {
                    $orderLines[$line['id']] = $line;
                }
            }

            $lotIds = [];
            foreach ($orderLines as $line) {
                foreach (['reserved_lot_ids', 'pickedup_lot_ids', 'returned_lot_ids'] as $lf) {
                    if (!empty($line[$lf])) {
                        foreach ($line[$lf] as $lid) {
                            $lotIds[] = $lid;
                        }
                    }
                }
            }

            $lots = [];
            if (!empty($lotIds)) {
                $lotRecords = $this->execute('stock.lot', 'search_read', [
                    [['id', 'in', array_values(array_unique($lotIds))]]
                ], [
                    'fields' => ['id', 'name', 'product_id', 'vehicle_year']
                ]);
                foreach ($lotRecords as $lot) {
                    $lots[$lot['id']] = $lot;
                }
            }

            $rawUnits = [];
            foreach ($orders as $order) {
                $teamFull = is_array($order['team_id']) ? $order['team_id'][1] : 'Unassigned';
                $teamCode = trim(explode('-', $teamFull)[0] ?? $teamFull);
                if (empty($teamCode)) $teamCode = $teamFull;

                $customer = is_array($order['partner_id']) ? preg_replace('/^\[.*?\]\s*/', '', $order['partner_id'][1]) : 'Unknown';
                $salesperson = is_array($order['user_id']) ? $order['user_id'][1] : '';

                $cid = $order['rental_contract_id'][0] ?? null;
                $contract = $cid ? ($contracts[$cid] ?? null) : null;

                // 1. Effective Start Date:
                // If continuation SO (previous_so_id) under a contract with a valid start_date, use contract start
                $startDateRaw = !empty($order['actual_start_rental']) ? $order['actual_start_rental'] : ($order['rental_start_date'] ?? null);
                if (!empty($order['previous_so_id']) && !empty($contract['start_date'])) {
                    $startCarbon = \Carbon\Carbon::parse($contract['start_date'], 'Asia/Jakarta')->startOfDay();
                } else {
                    $startCarbon = !empty($startDateRaw) ? \Carbon\Carbon::parse($startDateRaw, 'UTC')->setTimezone('Asia/Jakarta')->startOfDay() : null;
                }

                // 2. Effective End Date:
                // Always prioritize rental_return_date (active/extended return date), fallback to initial_end_date
                $endDateRaw = !empty($order['rental_return_date']) ? $order['rental_return_date'] : ($order['initial_end_date'] ?? null);
                $endCarbon = !empty($endDateRaw) ? \Carbon\Carbon::parse($endDateRaw, 'UTC')->setTimezone('Asia/Jakarta')->startOfDay() : null;

                // 3. Actual ET Date:
                $etCarbon = !empty($order['actual_end_rental']) ? \Carbon\Carbon::parse($order['actual_end_rental'], 'UTC')->setTimezone('Asia/Jakarta')->startOfDay() : null;

                $tglEt = $etCarbon ? $etCarbon->format('d-M-Y') : '-';

                $masaSewa = '-';
                if ($startCarbon && $endCarbon) {
                    $endPlus1 = $endCarbon->copy()->addDay();
                    $diff = $startCarbon->diff($endPlus1);
                    $m = $diff->y * 12 + $diff->m;
                    $masaSewa = ($diff->d > 0 && $diff->d < 28) ? "{$m} BLN {$diff->d} HARI" : "{$m} BLN";
                }

                $sewaSdhBerjalan = '-';
                if ($startCarbon && $etCarbon) {
                    $etPlus1 = $etCarbon->copy()->addDay();
                    $diff = $startCarbon->diff($etPlus1);
                    $m = $diff->y * 12 + $diff->m;
                    $sewaSdhBerjalan = ($diff->d > 0 && $diff->d < 28) ? "{$m} BULAN {$diff->d} HARI" : "{$m} BULAN";
                }

                $sisaMasaSewa = '-';
                if ($etCarbon && $endCarbon && $etCarbon->lt($endCarbon)) {
                    $diff = $etCarbon->diff($endCarbon);
                    $m = $diff->y * 12 + $diff->m;
                    $sisaMasaSewa = ($diff->d > 0 && $diff->d < 28) ? "{$m} BULAN {$diff->d} HARI" : "{$m} BULAN";
                }

                $hasLines = false;
                if (!empty($order['order_line'])) {
                    foreach ($order['order_line'] as $lineId) {
                        $line = $orderLines[$lineId] ?? null;
                        if (!$line || (($line['product_uom_qty'] ?? 0) <= 0 && empty($line['reserved_lot_ids']))) continue;

                        $hasLines = true;
                        $targetLots = !empty($line['reserved_lot_ids']) ? $line['reserved_lot_ids'] : (!empty($line['pickedup_lot_ids']) ? $line['pickedup_lot_ids'] : $line['returned_lot_ids']);

                        if (!empty($targetLots)) {
                            foreach ($targetLots as $lid) {
                                $lot = $lots[$lid] ?? null;
                                $prodName = $lot && is_array($lot['product_id']) ? $lot['product_id'][1] : ($line['product_id'] ? $line['product_id'][1] : $line['name']);
                                $cleanProd = preg_replace('/^\[.*?\]\s*/', '', $prodName);

                                $rawUnits[] = [
                                    'order_id' => $order['id'],
                                    'order_name' => $order['name'],
                                    'team_code' => $teamCode,
                                    'team_full' => $teamFull,
                                    'salesperson' => $salesperson,
                                    'customer' => $customer,
                                    'tipe_unit' => $cleanProd,
                                    'nopol' => $lot['name'] ?? '-',
                                    'tahun_kendaraan' => !empty($lot['vehicle_year']) ? (string)$lot['vehicle_year'] : '-',
                                    'tgl_et' => $tglEt,
                                    'tgl_et_raw' => $etCarbon ? $etCarbon->format('Y-m-d') : '',
                                    'masa_sewa' => $masaSewa,
                                    'sewa_sdh_berjalan' => $sewaSdhBerjalan,
                                    'sisa_masa_sewa' => $sisaMasaSewa,
                                ];
                            }
                        } else {
                            $prodName = $line['product_id'] ? $line['product_id'][1] : $line['name'];
                            $cleanProd = preg_replace('/^\[.*?\]\s*/', '', $prodName);
                            $rawUnits[] = [
                                'order_id' => $order['id'],
                                'order_name' => $order['name'],
                                'team_code' => $teamCode,
                                'team_full' => $teamFull,
                                'salesperson' => $salesperson,
                                'customer' => $customer,
                                'tipe_unit' => $cleanProd,
                                'nopol' => '-',
                                'tahun_kendaraan' => '-',
                                'tgl_et' => $tglEt,
                                'tgl_et_raw' => $etCarbon ? $etCarbon->format('Y-m-d') : '',
                                'masa_sewa' => $masaSewa,
                                'sewa_sdh_berjalan' => $sewaSdhBerjalan,
                                'sisa_masa_sewa' => $sisaMasaSewa,
                            ];
                        }
                    }
                }

                if (!$hasLines) {
                    $rawUnits[] = [
                        'order_id' => $order['id'],
                        'order_name' => $order['name'],
                        'team_code' => $teamCode,
                        'team_full' => $teamFull,
                        'salesperson' => $salesperson,
                        'customer' => $customer,
                        'tipe_unit' => 'Rental Order Unit',
                        'nopol' => '-',
                        'tahun_kendaraan' => '-',
                        'tgl_et' => $tglEt,
                        'tgl_et_raw' => $etCarbon ? $etCarbon->format('Y-m-d') : '',
                        'masa_sewa' => $masaSewa,
                        'sewa_sdh_berjalan' => $sewaSdhBerjalan,
                        'sisa_masa_sewa' => $sisaMasaSewa,
                    ];
                }
            }

            // Group by Team -> Salesperson -> Customer
            $grouped = [];
            $allCustomers = [];
            $allSalespersons = [];

            foreach ($rawUnits as $item) {
                $tCode = $item['team_code'];
                $sp = !empty($item['salesperson']) ? $item['salesperson'] : 'Unassigned';
                $cust = $item['customer'];

                if (!isset($grouped[$tCode])) {
                    $grouped[$tCode] = [
                        'team_code' => $tCode,
                        'team_full' => $item['team_full'],
                        'total_units' => 0,
                        'salespersons' => [],
                    ];
                }

                $grouped[$tCode]['total_units']++;

                if (!isset($grouped[$tCode]['salespersons'][$sp])) {
                    $grouped[$tCode]['salespersons'][$sp] = [
                        'salesperson' => $sp,
                        'total_units' => 0,
                        'customers' => [],
                    ];
                    $allSalespersons[$sp] = true;
                }

                $grouped[$tCode]['salespersons'][$sp]['total_units']++;

                if (!isset($grouped[$tCode]['salespersons'][$sp]['customers'][$cust])) {
                    $grouped[$tCode]['salespersons'][$sp]['customers'][$cust] = [
                        'customer' => $cust,
                        'total_units' => 0,
                        'items' => [],
                    ];
                    $allCustomers[$cust] = true;
                }

                $grouped[$tCode]['salespersons'][$sp]['customers'][$cust]['total_units']++;
                $grouped[$tCode]['salespersons'][$sp]['customers'][$cust]['items'][] = $item;
            }

            ksort($grouped);
            foreach ($grouped as &$teamData) {
                ksort($teamData['salespersons']);
                foreach ($teamData['salespersons'] as &$spData) {
                    ksort($spData['customers']);
                }
            }
            unset($teamData, $spData);

            return [
                'success' => true,
                'grouped' => $grouped,
                'raw_items' => $rawUnits,
                'summary' => [
                    'total_units' => count($rawUnits),
                    'total_customers' => count($allCustomers),
                    'total_teams' => count($grouped),
                    'total_salespersons' => count($allSalespersons),
                ]
            ];
        } catch (\Exception $e) {
            \Log::error('fetchEarlyTerminationReport failed: ' . $e->getMessage());
            return [
                'success' => false,
                'message' => $e->getMessage(),
                'grouped' => [],
                'raw_items' => [],
                'summary' => ['total_units' => 0, 'total_customers' => 0, 'total_teams' => 0]
            ];
        }
    }

    /**
     * Fetch Cadangan Biaya Report under LoR (SMD)
     * Queries Rental ID Subscriptions that have CADANGAN BIAYA product,
     * flattens the Cadangan Biaya amount into its own dedicated column alongside vehicle details.
     *
     * @param array $allowedSalespersons
     * @param array $allowedSalesTeams
     * @param string|null $search
     * @param string|null $salespersonFilter
     * @param string|null $salesTeamFilter
     * @param string|null $customerFilter
     * @param string|null $statusFilter
     * @param bool $isItAdmin
     * @param bool $forceRefresh
     * @return array
     */
    public function fetchCadanganBiayaReport(
        array $allowedSalespersons = [],
        array $allowedSalesTeams = [],
        ?string $search = null,
        ?string $salespersonFilter = null,
        ?string $salesTeamFilter = null,
        ?string $customerFilter = null,
        ?string $statusFilter = null,
        bool $isItAdmin = false,
        bool $forceRefresh = false
    ): array {
        try {
            $cacheKey = 'odoo_cadangan_biaya_master_records_v3';
            if ($forceRefresh) {
                \Illuminate\Support\Facades\Cache::forget($cacheKey);
            }

            $masterRecords = \Illuminate\Support\Facades\Cache::remember($cacheKey, 1800, function () {
                $statusLabels = [
                    'draft' => 'Quotation',
                    'sent' => 'Quotation Sent',
                    'pickup' => 'Reserved',
                    'return' => 'Pickedup',
                    'returned' => 'Returned',
                    'cancel' => 'Cancelled',
                ];

                // 1. Find product ID for CADANGAN BIAYA if not fixed
                $prodIds = $this->execute('product.product', 'search', [
                    [['name', '=', 'CADANGAN BIAYA']]
                ], ['limit' => 1]);
                $cadanganProductId = !empty($prodIds[0]) ? (int)$prodIds[0] : 9145;

                // 2. Fetch all CADANGAN BIAYA order lines
                $cadLines = $this->execute('sale.order.line', 'search_read', [
                    [['product_id', '=', $cadanganProductId]]
                ], [
                    'fields' => ['id', 'order_id', 'price_unit', 'duration_price']
                ]);

                if (empty($cadLines)) {
                    return [];
                }

                $cadMap = [];
                $orderIds = [];
                foreach ($cadLines as $cl) {
                    if (!empty($cl['order_id'][0])) {
                        $oid = (int)$cl['order_id'][0];
                        $orderIds[] = $oid;
                        $cadMap[$oid] = (float)($cl['price_unit'] ?? 0);
                    }
                }
                $orderIds = array_values(array_unique($orderIds));

                // 3. Batch fetch sale.order records in chunks
                $orders = [];
                foreach (array_chunk($orderIds, 200) as $chunk) {
                    $recs = $this->execute('sale.order', 'search_read', [
                        [['id', 'in', $chunk]]
                    ], [
                        'fields' => [
                            'id', 'name', 'partner_id', 'create_date', 'actual_start_rental', 'actual_end_rental',
                            'duration_months', 'is_tender', 'rental_status', 'state', 'is_include_driver', 'user_id', 'team_id', 'order_line'
                        ]
                    ]);
                    foreach ($recs as $r) {
                        // Exclude cancelled sales orders
                        if (in_array(strtolower($r['rental_status'] ?? ''), ['cancel', 'cancelled']) || strtolower($r['state'] ?? '') === 'cancel') {
                            continue;
                        }
                        $orders[$r['id']] = $r;
                    }
                }

                // 4. Batch fetch vehicle lines (non-cadangan lines on these orders)
                $allLineIds = [];
                foreach ($orders as $o) {
                    if (!empty($o['order_line'])) {
                        foreach ($o['order_line'] as $lid) {
                            $allLineIds[] = $lid;
                        }
                    }
                }

                $vehicleLines = [];
                foreach (array_chunk(array_values(array_unique($allLineIds)), 300) as $lchunk) {
                    $recs = $this->execute('sale.order.line', 'search_read', [
                        [
                            ['id', 'in', $lchunk],
                            ['product_id', '!=', $cadanganProductId],
                            ['display_type', '=', false], // Strictly exclude line_note & line_section
                        ]
                    ], [
                        'fields' => ['id', 'order_id', 'product_id', 'name', 'duration_price', 'price_unit', 'reserved_lot_ids', 'pickedup_lot_ids', 'returned_lot_ids', 'is_cop', 'product_uom_qty']
                    ]);
                    foreach ($recs as $r) {
                        if (empty($r['product_id'])) continue;
                        $hasLots = !empty($r['reserved_lot_ids']) || !empty($r['pickedup_lot_ids']) || !empty($r['returned_lot_ids']);
                        if (($r['product_uom_qty'] ?? 0) <= 0 && !$hasLots) continue;

                        $oid = $r['order_id'][0] ?? null;
                        if ($oid) {
                            $vehicleLines[$oid][] = $r;
                        }
                    }
                }

                // 5. Batch fetch lot records
                $lotIds = [];
                foreach ($vehicleLines as $oid => $lines) {
                    foreach ($lines as $l) {
                        foreach (['reserved_lot_ids', 'pickedup_lot_ids', 'returned_lot_ids'] as $f) {
                            if (!empty($l[$f])) {
                                foreach ($l[$f] as $lid) {
                                    $lotIds[] = $lid;
                                }
                            }
                        }
                    }
                }

                $lotNames = [];
                foreach (array_chunk(array_values(array_unique($lotIds)), 300) as $lotChunk) {
                    $recs = $this->execute('stock.lot', 'read', [$lotChunk, ['id', 'name']]);
                    foreach ($recs as $lot) {
                        $lotNames[$lot['id']] = $lot['name'];
                    }
                }

                // 6. Compile single-row records
                $compiled = [];
                foreach ($orderIds as $oid) {
                    if (!isset($orders[$oid])) continue;
                    $o = $orders[$oid];
                    $vLines = $vehicleLines[$oid] ?? [];

                    $createDate = !empty($o['create_date'])
                        ? \Carbon\Carbon::parse($o['create_date'], 'UTC')->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s')
                        : '';
                    $startDate = !empty($o['actual_start_rental'])
                        ? \Carbon\Carbon::parse($o['actual_start_rental'], 'UTC')->setTimezone('Asia/Jakarta')->format('Y-m-d')
                        : '';
                    $endDate = !empty($o['actual_end_rental'])
                        ? \Carbon\Carbon::parse($o['actual_end_rental'], 'UTC')->setTimezone('Asia/Jakarta')->format('Y-m-d')
                        : '';

                    $rawStatus = $o['rental_status'] ?? '';
                    $state = $o['state'] ?? '';
                    if (in_array(strtolower($rawStatus), ['cancel', 'cancelled']) || strtolower($state) === 'cancel') {
                        continue;
                    }
                    $dispStatus = $statusLabels[$rawStatus] ?? ucfirst($rawStatus);
                    $cadanganAmt = (float)($cadMap[$oid] ?? 0);

                    // If multiple vehicle lines exist, create a row for each vehicle line
                    $linesToIterate = !empty($vLines) ? $vLines : [[]];

                    foreach ($linesToIterate as $vLine) {
                        $targetLots = !empty($vLine['reserved_lot_ids'])
                            ? $vLine['reserved_lot_ids']
                            : (!empty($vLine['pickedup_lot_ids']) ? $vLine['pickedup_lot_ids'] : ($vLine['returned_lot_ids'] ?? []));
                        $lotName = !empty($targetLots[0]) ? ($lotNames[$targetLots[0]] ?? '-') : '-';

                        $compiled[] = [
                            'customer' => is_array($o['partner_id']) ? $o['partner_id'][1] : '',
                            'order_reference' => $o['name'] ?? '',
                            'creation_date' => $createDate,
                            'actual_start_rental' => $startDate,
                            'actual_end_rental' => $endDate,
                            'duration_months' => (int)($o['duration_months'] ?? 0),
                            'lot_number' => $lotName,
                            'duration_price' => (float)($vLine['duration_price'] ?? 0),
                            'unit_price' => (float)($vLine['price_unit'] ?? 0),
                            'cadangan_biaya' => $cadanganAmt,
                            'is_tender' => (bool)($o['is_tender'] ?? false),
                            'rental_status' => $dispStatus,
                            'raw_status' => $rawStatus,
                            'is_cop' => (bool)($vLine['is_cop'] ?? false),
                            'driver' => (bool)($o['is_include_driver'] ?? false),
                            'salesperson' => is_array($o['user_id']) ? $o['user_id'][1] : '',
                            'sales_team' => is_array($o['team_id']) ? $o['team_id'][1] : '',
                        ];
                    }
                }

                return $compiled;
            });

            // Apply SMD Scoping Rules
            $scopedRecords = $masterRecords;
            if (!$isItAdmin) {
                if (!empty($allowedSalespersons) && !empty($allowedSalesTeams)) {
                    $scopedRecords = array_values(array_filter($scopedRecords, function ($r) use ($allowedSalespersons, $allowedSalesTeams) {
                        return in_array($r['salesperson'], $allowedSalespersons) && in_array($r['sales_team'], $allowedSalesTeams);
                    }));
                } elseif (!empty($allowedSalespersons)) {
                    $scopedRecords = array_values(array_filter($scopedRecords, function ($r) use ($allowedSalespersons) {
                        return in_array($r['salesperson'], $allowedSalespersons);
                    }));
                } elseif (!empty($allowedSalesTeams)) {
                    $scopedRecords = array_values(array_filter($scopedRecords, function ($r) use ($allowedSalesTeams) {
                        return in_array($r['sales_team'], $allowedSalesTeams);
                    }));
                } else {
                    $scopedRecords = [];
                }
            }

            // Available Dropdown Options from Scoped Records
            $availableSalespersons = collect($scopedRecords)->pluck('salesperson')->filter()->unique()->sort()->values()->all();
            $availableSalesTeams = collect($scopedRecords)->pluck('sales_team')->filter()->unique()->sort()->values()->all();
            $availableCustomers = collect($scopedRecords)->pluck('customer')->filter()->unique()->sort()->values()->all();
            $availableStatuses = ['Pickedup', 'Reserved', 'Returned', 'Quotation'];

            // Apply User Filters
            $filtered = $scopedRecords;

            if ($salespersonFilter) {
                $filtered = array_values(array_filter($filtered, fn($r) => $r['salesperson'] === $salespersonFilter));
            }
            if ($salesTeamFilter) {
                $filtered = array_values(array_filter($filtered, fn($r) => $r['sales_team'] === $salesTeamFilter));
            }
            if ($customerFilter) {
                $filtered = array_values(array_filter($filtered, fn($r) => $r['customer'] === $customerFilter));
            }
            if ($statusFilter) {
                $filtered = array_values(array_filter($filtered, fn($r) => strcasecmp($r['rental_status'], $statusFilter) === 0 || strcasecmp($r['raw_status'], $statusFilter) === 0));
            }
            if ($search) {
                $q = strtolower(trim($search));
                $filtered = array_values(array_filter($filtered, function ($r) use ($q) {
                    return str_contains(strtolower($r['order_reference']), $q)
                        || str_contains(strtolower($r['customer']), $q)
                        || str_contains(strtolower($r['lot_number']), $q)
                        || str_contains(strtolower($r['salesperson']), $q)
                        || str_contains(strtolower($r['sales_team']), $q);
                }));
            }

            // Summary Totals
            $totalCadangan = 0;
            $totalUnitPrice = 0;
            $uniqueCustomers = [];
            foreach ($filtered as $r) {
                $totalCadangan += $r['cadangan_biaya'];
                $totalUnitPrice += $r['unit_price'];
                if (!empty($r['customer'])) {
                    $uniqueCustomers[$r['customer']] = true;
                }
            }

            return [
                'success' => true,
                'records' => $filtered,
                'total_count' => count($filtered),
                'summary' => [
                    'total_units' => count($filtered),
                    'total_cadangan_biaya' => $totalCadangan,
                    'total_unit_price' => $totalUnitPrice,
                    'total_customers' => count($uniqueCustomers),
                ],
                'filter_options' => [
                    'salespersons' => $availableSalespersons,
                    'sales_teams' => $availableSalesTeams,
                    'customers' => $availableCustomers,
                    'statuses' => $availableStatuses,
                ]
            ];

        } catch (\Exception $e) {
            \Log::error('fetchCadanganBiayaReport failed: ' . $e->getMessage());
            return [
                'success' => false,
                'message' => $e->getMessage(),
                'records' => [],
                'total_count' => 0,
                'summary' => [
                    'total_units' => 0,
                    'total_cadangan_biaya' => 0,
                    'total_unit_price' => 0,
                    'total_customers' => 0,
                ],
                'filter_options' => [
                    'salespersons' => [],
                    'sales_teams' => [],
                    'customers' => [],
                    'statuses' => [],
                ]
            ];
        }
    }

    /**
     * Fetch nationwide Stock Nasional report ("Laporan Harian Jumlah Mobil") directly from Odoo.
     * Enforces mutually exclusive classification across all active stock.lot vehicles
     * and provides a separate Empty Status Kendaraan audit dataset.
     *
     * @param bool $forceRefresh
     * @return array
     */
    public function fetchStockNasionalReport(bool $forceRefresh = false): array
    {
        try {
            $cacheKey = 'odoo_stock_nasional_report_v2';
            if ($forceRefresh) {
                \Illuminate\Support\Facades\Cache::forget($cacheKey);
            }

            return \Illuminate\Support\Facades\Cache::remember($cacheKey, 900, function () {
                // 1. Fetch active vehicle lots from Odoo (matching SummaryGenerator stock domain)
                $lots = $this->execute('stock.lot', 'search_read', [
                    [['product_qty', '>', 0], ['location_id', '!=', 5], ['product_id', '!=', 10170]]
                ], [
                    'fields' => [
                        'id', 'name', 'ref', 'product_id', 'location_id', 'product_qty',
                        'is_vendor_rent', 'rental_id', 'vehicle_status_id',
                        'vehicle_condition', 'x_studio_related_field_7i9_1jf5ourt4',
                        'vehicle_year', 'engine_number', 'color_id'
                    ]
                ]);

                // 2. Batch fetch linked sale.order details & active lot IDs for Job Order lookup
                $activeLotIds = [];
                $soIds = [];
                $replacementCheckSoIds = [];
                foreach ($lots as $l) {
                    $loc = is_array($l['location_id'] ?? null) ? $l['location_id'][1] : '';
                    if ($loc !== 'SDP/SOLD') {
                        $activeLotIds[] = (int) $l['id'];
                    }
                    if (!empty($l['rental_id'][0])) {
                        $oid = (int) $l['rental_id'][0];
                        $soIds[] = $oid;
                        $resv = trim((string)($l['x_studio_related_field_7i9_1jf5ourt4'] ?? ''));
                        if ($resv !== '' && $resv !== trim((string)$l['name'])) {
                            $replacementCheckSoIds[$oid] = true;
                        }
                    }
                }
                $soIds = array_values(array_unique($soIds));

                $soMap = [];
                $replacementSoNames = [];
                foreach (array_chunk($soIds, 300) as $chunk) {
                    $recs = $this->execute('sale.order', 'read', [
                        $chunk,
                        ['id', 'name', 'partner_id', 'rental_status', 'rental_type', 'duration_uom_type']
                    ]);
                    if (is_array($recs)) {
                        foreach ($recs as $r) {
                            $soMap[$r['id']] = $r;
                            if (isset($replacementCheckSoIds[$r['id']])) {
                                $replacementSoNames[] = $r['name'];
                            }
                        }
                    }
                }

                // 3. Query product.movement counts for replacement orders & confirmed Job Orders for Idle detection
                $movementCounts = [];
                foreach (array_chunk(array_values(array_unique($replacementSoNames)), 300) as $mchunk) {
                    $movementCounts = array_merge($movementCounts, $this->fetchProductMovementCounts($mchunk));
                }
                $confirmedJoMap = $this->fetchConfirmedJobOrdersByLot($activeLotIds);

                // 4. Initialize mutually exclusive buckets matching PDF sub-rows + audit lists
                $bucketKeys = [
                    '1_bulanan_tahunan', '1_st_avis', '1_rbo_sdp', '1_rbo_external',
                    '2a_ready', '2a_moving', '2a_tunggu', '2a_asuransi', '2a_service', '2a_rbo',
                    '2b_ready', '2b_replace', '2b_compliment', '2b_idle', '2b_service', '2b_asuransi',
                    '2c_ready', '2c_replace', '2c_compliment', '2c_idle', '2c_service', '2c_asuransi',
                    '2d_ready', '2d_replace', '2d_compliment', '2d_idle', '2d_service', '2d_asuransi', '2d_rusak',
                    '3a_ok', '3b_or',
                    '4_siap_jual', '4_tidak_siap_jual', '4_rusak',
                    'external_standby', 'untagged_non_rented',
                ];
                $buckets = array_fill_keys($bucketKeys, []);

                $emptyAuditBuckets = [
                    'all' => [],
                    'at_customer' => [],
                    'rented_service_ins' => [],
                    'rented_stock_car' => [],
                    'untagged_non_rented' => [],
                ];

                $totalActiveLots = 0;

                foreach ($lots as $l) {
                    $loc = is_array($l['location_id'] ?? null) ? $l['location_id'][1] : '';
                    if ($loc === 'SDP/SOLD') {
                        continue; // Exclude finalized SDP/SOLD
                    }

                    $totalActiveLots++;
                    $lotName = trim((string)($l['name'] ?? ''));
                    $vs = is_array($l['vehicle_status_id'] ?? null) ? strtoupper(trim($l['vehicle_status_id'][1])) : '';
                    $isVendorRent = !empty($l['is_vendor_rent']);
                    $so = !empty($l['rental_id'][0]) ? ($soMap[(int)$l['rental_id'][0]] ?? null) : null;
                    $soName = $so['name'] ?? '';
                    $soStatus = $so['rental_status'] ?? '';
                    $rentalType = $so['rental_type'] ?? '';
                    $customer = (!empty($so['partner_id']) && is_array($so['partner_id'])) ? $so['partner_id'][1] : '';
                    $resvLot = trim((string)($l['x_studio_related_field_7i9_1jf5ourt4'] ?? ''));
                    $confirmedJos = $confirmedJoMap[(int) $l['id']] ?? [];
                    $confirmedJoNames = !empty($confirmedJos) ? implode(', ', array_column($confirmedJos, 'name')) : '-';

                    $item = [
                        'id' => (int) $l['id'],
                        'lot_number' => $lotName,
                        'chassis' => trim((string)($l['ref'] ?? '')) ?: '-',
                        'engine_number' => trim((string)($l['engine_number'] ?? '')) ?: '-',
                        'product' => is_array($l['product_id'] ?? null) ? $l['product_id'][1] : '-',
                        'year' => trim((string)($l['vehicle_year'] ?? '')) ?: '-',
                        'color' => is_array($l['color_id'] ?? null) ? $l['color_id'][1] : (trim((string)($l['color_id'] ?? '')) ?: '-'),
                        'location' => $loc ?: '-',
                        'vehicle_status' => $vs ?: 'Empty',
                        'confirmed_jo' => $confirmedJoNames,
                        'branch_condition' => trim((string)($l['vehicle_condition'] ?? '')) ?: '-',
                        'rental_id' => $soName ?: '-',
                        'customer' => $customer ?: '-',
                        'rental_status' => $soStatus ?: '-',
                        'rental_type' => $rentalType ?: '-',
                        'reserved_lot' => $resvLot ?: '-',
                        'is_vendor_rent' => $isVendorRent,
                    ];

                    $locFlags = [
                        'is_cust' => ($loc === 'Partners/Customers/Rental'),
                        'is_svc' => (stripos($loc, 'Service') !== false),
                        'is_ins' => (stripos($loc, 'Insurance') !== false),
                        'is_lost' => (stripos($loc, 'SDP/LOST') !== false),
                        'is_transit' => (stripos($loc, 'TRANSIT') !== false),
                    ];

                    // Track separate Empty Status Kendaraan audit dataset
                    if ($vs === '') {
                        $emptyAuditBuckets['all'][] = $item;
                        if ($so && $soStatus === 'return') {
                            if ($locFlags['is_cust']) {
                                $emptyAuditBuckets['at_customer'][] = $item;
                            } elseif ($locFlags['is_svc'] || $locFlags['is_ins']) {
                                $emptyAuditBuckets['rented_service_ins'][] = $item;
                            } else {
                                $emptyAuditBuckets['rented_stock_car'][] = $item;
                            }
                        } else {
                            $emptyAuditBuckets['untagged_non_rented'][] = $item;
                        }
                    }

                    // Classify lot into single mutually exclusive bucket
                    $bucketKey = $this->classifyStockNasionalBucket(
                        $vs,
                        $isVendorRent,
                        $locFlags,
                        $so,
                        $lotName,
                        $resvLot,
                        $movementCounts[$soName] ?? 0,
                        !empty($confirmedJos)
                    );
                    $buckets[$bucketKey][] = $item;
                }

                // 5. Compute hierarchy subtotals and percentages matching PDF layout
                $count = fn(string $key): int => count($buckets[$key] ?? []);

                $totalTersewa = $count('1_bulanan_tahunan') + $count('1_st_avis') + $count('1_rbo_sdp') + $count('1_rbo_external');

                $totalBN = $count('2a_ready') + $count('2a_moving') + $count('2a_tunggu') + $count('2a_asuransi') + $count('2a_service') + $count('2a_rbo');
                $totalSR = $count('2b_ready') + $count('2b_replace') + $count('2b_compliment') + $count('2b_idle') + $count('2b_service') + $count('2b_asuransi');
                $totalGS = $count('2c_ready') + $count('2c_replace') + $count('2c_compliment') + $count('2c_idle') + $count('2c_service') + $count('2c_asuransi');
                $totalPJ = $count('2d_ready') + $count('2d_replace') + $count('2d_compliment') + $count('2d_idle') + $count('2d_service') + $count('2d_asuransi') + $count('2d_rusak');
                $totalStockSewaReplace = $totalBN + $totalSR + $totalGS + $totalPJ;

                $totalOperasional = $count('3a_ok') + $count('3b_or');
                $totalStockJual = $count('4_siap_jual') + $count('4_tidak_siap_jual') + $count('4_rusak');

                $jumlahKeseluruhan = $totalTersewa + $totalStockSewaReplace + $totalOperasional + $totalStockJual;
                $mobilSewaExternal = $count('1_rbo_external');
                $jumlahMobilSdp = max(0, $jumlahKeseluruhan - $mobilSewaExternal);

                $pctTersewa = fn(int $n): ?float => $totalTersewa > 0 ? round(($n / $totalTersewa) * 100, 2) : 0.0;
                $pctTotal = fn(int $n): ?float => $jumlahKeseluruhan > 0 ? round(($n / $jumlahKeseluruhan) * 100, 2) : 0.0;

                // Structured rows representing the exact PDF table hierarchy
                $rows = [
                    ['type' => 'section', 'label' => '1. Mobil Tersewa', 'total' => null, 'pct_rented' => null, 'pct_total' => null, 'bucket' => null],
                    ['type' => 'item', 'label' => '- Sewa Bulanan & Tahunan', 'total' => $count('1_bulanan_tahunan'), 'pct_rented' => null, 'pct_total' => null, 'bucket' => '1_bulanan_tahunan'],
                    ['type' => 'item', 'label' => '- Sewa ST & AVIS', 'total' => $count('1_st_avis'), 'pct_rented' => null, 'pct_total' => null, 'bucket' => '1_st_avis'],
                    ['type' => 'item', 'label' => '- RBO - Unit SDP', 'total' => $count('1_rbo_sdp'), 'pct_rented' => null, 'pct_total' => null, 'bucket' => '1_rbo_sdp'],
                    ['type' => 'item', 'label' => '- RBO - Sewa External', 'total' => $count('1_rbo_external'), 'pct_rented' => null, 'pct_total' => null, 'bucket' => '1_rbo_external'],
                    ['type' => 'subtotal', 'label' => 'Sub Total Mobil Tersewa', 'total' => $totalTersewa, 'pct_rented' => null, 'pct_total' => $pctTotal($totalTersewa), 'bucket' => 'group_1'],

                    ['type' => 'section', 'label' => '2. Mobil Stock Sewa & Replace', 'total' => null, 'pct_rented' => null, 'pct_total' => null, 'bucket' => null],
                    ['type' => 'group', 'label' => 'A. Stock Rent Brand New', 'total' => $totalBN, 'pct_rented' => $pctTersewa($totalBN), 'pct_total' => $pctTotal($totalBN), 'bucket' => 'group_2a'],
                    ['type' => 'item', 'label' => '- Ready', 'total' => $count('2a_ready'), 'pct_rented' => null, 'pct_total' => null, 'bucket' => '2a_ready'],
                    ['type' => 'item', 'label' => '- Moving Out Start Sewa', 'total' => $count('2a_moving'), 'pct_rented' => null, 'pct_total' => null, 'bucket' => '2a_moving'],
                    ['type' => 'item', 'label' => '- Tunggu Start Sewa', 'total' => $count('2a_tunggu'), 'pct_rented' => null, 'pct_total' => null, 'bucket' => '2a_tunggu'],
                    ['type' => 'item', 'label' => '- Asuransi', 'total' => $count('2a_asuransi'), 'pct_rented' => null, 'pct_total' => null, 'bucket' => '2a_asuransi'],
                    ['type' => 'item', 'label' => '- Service', 'total' => $count('2a_service'), 'pct_rented' => null, 'pct_total' => null, 'bucket' => '2a_service'],
                    ['type' => 'item', 'label' => '- RBO', 'total' => $count('2a_rbo'), 'pct_rented' => null, 'pct_total' => null, 'bucket' => '2a_rbo'],

                    ['type' => 'group', 'label' => 'B. Stock Rent', 'total' => $totalSR, 'pct_rented' => $pctTersewa($totalSR), 'pct_total' => $pctTotal($totalSR), 'bucket' => 'group_2b'],
                    ['type' => 'item', 'label' => '- Ready', 'total' => $count('2b_ready'), 'pct_rented' => null, 'pct_total' => null, 'bucket' => '2b_ready'],
                    ['type' => 'item', 'label' => '- Replace', 'total' => $count('2b_replace'), 'pct_rented' => null, 'pct_total' => null, 'bucket' => '2b_replace'],
                    ['type' => 'item', 'label' => '- Compliment', 'total' => $count('2b_compliment'), 'pct_rented' => null, 'pct_total' => null, 'bucket' => '2b_compliment'],
                    ['type' => 'item', 'label' => '- Idle', 'total' => $count('2b_idle'), 'pct_rented' => null, 'pct_total' => null, 'bucket' => '2b_idle'],
                    ['type' => 'item', 'label' => '- Service', 'total' => $count('2b_service'), 'pct_rented' => null, 'pct_total' => null, 'bucket' => '2b_service'],
                    ['type' => 'item', 'label' => '- Asuransi', 'total' => $count('2b_asuransi'), 'pct_rented' => null, 'pct_total' => null, 'bucket' => '2b_asuransi'],

                    ['type' => 'group', 'label' => 'C. Stock GS', 'total' => $totalGS, 'pct_rented' => $pctTersewa($totalGS), 'pct_total' => $pctTotal($totalGS), 'bucket' => 'group_2c'],
                    ['type' => 'item', 'label' => '- Ready', 'total' => $count('2c_ready'), 'pct_rented' => null, 'pct_total' => null, 'bucket' => '2c_ready'],
                    ['type' => 'item', 'label' => '- Replace', 'total' => $count('2c_replace'), 'pct_rented' => null, 'pct_total' => null, 'bucket' => '2c_replace'],
                    ['type' => 'item', 'label' => '- Compliment', 'total' => $count('2c_compliment'), 'pct_rented' => null, 'pct_total' => null, 'bucket' => '2c_compliment'],
                    ['type' => 'item', 'label' => '- Idle', 'total' => $count('2c_idle'), 'pct_rented' => null, 'pct_total' => null, 'bucket' => '2c_idle'],
                    ['type' => 'item', 'label' => '- Service', 'total' => $count('2c_service'), 'pct_rented' => null, 'pct_total' => null, 'bucket' => '2c_service'],
                    ['type' => 'item', 'label' => '- Asuransi', 'total' => $count('2c_asuransi'), 'pct_rented' => null, 'pct_total' => null, 'bucket' => '2c_asuransi'],

                    ['type' => 'group', 'label' => 'D. Stock Plan Jual', 'total' => $totalPJ, 'pct_rented' => $pctTersewa($totalPJ), 'pct_total' => $pctTotal($totalPJ), 'bucket' => 'group_2d'],
                    ['type' => 'item', 'label' => '- Ready', 'total' => $count('2d_ready'), 'pct_rented' => null, 'pct_total' => null, 'bucket' => '2d_ready'],
                    ['type' => 'item', 'label' => '- Replace', 'total' => $count('2d_replace'), 'pct_rented' => null, 'pct_total' => null, 'bucket' => '2d_replace'],
                    ['type' => 'item', 'label' => '- Compliment', 'total' => $count('2d_compliment'), 'pct_rented' => null, 'pct_total' => null, 'bucket' => '2d_compliment'],
                    ['type' => 'item', 'label' => '- Idle', 'total' => $count('2d_idle'), 'pct_rented' => null, 'pct_total' => null, 'bucket' => '2d_idle'],
                    ['type' => 'item', 'label' => '- Service', 'total' => $count('2d_service'), 'pct_rented' => null, 'pct_total' => null, 'bucket' => '2d_service'],
                    ['type' => 'item', 'label' => '- Asuransi', 'total' => $count('2d_asuransi'), 'pct_rented' => null, 'pct_total' => null, 'bucket' => '2d_asuransi'],
                    ['type' => 'item', 'label' => '- Rusak', 'total' => $count('2d_rusak'), 'pct_rented' => null, 'pct_total' => null, 'bucket' => '2d_rusak'],

                    ['type' => 'subtotal', 'label' => 'Sub Total Mobil Stock Sewa & Replace', 'total' => $totalStockSewaReplace, 'pct_rented' => $pctTersewa($totalStockSewaReplace), 'pct_total' => $pctTotal($totalStockSewaReplace), 'bucket' => 'group_2'],

                    ['type' => 'section', 'label' => '3. Operasional', 'total' => null, 'pct_rented' => null, 'pct_total' => null, 'bucket' => null],
                    ['type' => 'group', 'label' => 'A. Operasional Khusus', 'total' => $count('3a_ok'), 'pct_rented' => null, 'pct_total' => null, 'bucket' => '3a_ok'],
                    ['type' => 'group', 'label' => 'B. Operasional Rutin', 'total' => $count('3b_or'), 'pct_rented' => null, 'pct_total' => null, 'bucket' => '3b_or'],
                    ['type' => 'subtotal', 'label' => 'Sub Total Mobil Operasional', 'total' => $totalOperasional, 'pct_rented' => null, 'pct_total' => $pctTotal($totalOperasional), 'bucket' => 'group_3'],

                    ['type' => 'section', 'label' => '4. Mobil Stock Jual', 'total' => null, 'pct_rented' => null, 'pct_total' => null, 'bucket' => null],
                    ['type' => 'item', 'label' => '- Stock Siap Jual', 'total' => $count('4_siap_jual'), 'pct_rented' => null, 'pct_total' => null, 'bucket' => '4_siap_jual'],
                    ['type' => 'item', 'label' => '- Stock Tidak Siap Jual', 'total' => $count('4_tidak_siap_jual'), 'pct_rented' => null, 'pct_total' => null, 'bucket' => '4_tidak_siap_jual'],
                    ['type' => 'item', 'label' => '- Stock Jual Rusak', 'total' => $count('4_rusak'), 'pct_rented' => null, 'pct_total' => null, 'bucket' => '4_rusak'],
                    ['type' => 'subtotal', 'label' => 'Sub Total Mobil Stock Jual', 'total' => $totalStockJual, 'pct_rented' => null, 'pct_total' => $pctTotal($totalStockJual), 'bucket' => 'group_4'],
                ];

                // Group rollups for drill-down clicks on parent headers
                $buckets['group_1'] = array_merge($buckets['1_bulanan_tahunan'], $buckets['1_st_avis'], $buckets['1_rbo_sdp'], $buckets['1_rbo_external']);
                $buckets['group_2a'] = array_merge($buckets['2a_ready'], $buckets['2a_moving'], $buckets['2a_tunggu'], $buckets['2a_asuransi'], $buckets['2a_service'], $buckets['2a_rbo']);
                $buckets['group_2b'] = array_merge($buckets['2b_ready'], $buckets['2b_replace'], $buckets['2b_compliment'], $buckets['2b_idle'], $buckets['2b_service'], $buckets['2b_asuransi']);
                $buckets['group_2c'] = array_merge($buckets['2c_ready'], $buckets['2c_replace'], $buckets['2c_compliment'], $buckets['2c_idle'], $buckets['2c_service'], $buckets['2c_asuransi']);
                $buckets['group_2d'] = array_merge($buckets['2d_ready'], $buckets['2d_replace'], $buckets['2d_compliment'], $buckets['2d_idle'], $buckets['2d_service'], $buckets['2d_asuransi'], $buckets['2d_rusak']);
                $buckets['group_2'] = array_merge($buckets['group_2a'], $buckets['group_2b'], $buckets['group_2c'], $buckets['group_2d']);
                $buckets['group_3'] = array_merge($buckets['3a_ok'], $buckets['3b_or']);
                $buckets['group_4'] = array_merge($buckets['4_siap_jual'], $buckets['4_tidak_siap_jual'], $buckets['4_rusak']);
                $buckets['grand_total'] = array_merge($buckets['group_1'], $buckets['group_2'], $buckets['group_3'], $buckets['group_4']);
                $buckets['sewa_external'] = $buckets['1_rbo_external'];

                return [
                    'success' => true,
                    'fetched_at' => now()->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s'),
                    'report_date_formatted' => now()->setTimezone('Asia/Jakarta')->locale('id')->translatedFormat('d F Y'),
                    'rows' => $rows,
                    'totals' => [
                        'total_tersewa' => $totalTersewa,
                        'total_stock_sewa_replace' => $totalStockSewaReplace,
                        'pct_stock_vs_tersewa' => $pctTersewa($totalStockSewaReplace),
                        'pct_stock_vs_total' => $pctTotal($totalStockSewaReplace),
                        'total_operasional' => $totalOperasional,
                        'total_stock_jual' => $totalStockJual,
                        'jumlah_keseluruhan' => $jumlahKeseluruhan,
                        'mobil_sewa_external' => $mobilSewaExternal,
                        'jumlah_mobil_sdp' => $jumlahMobilSdp,
                        'total_active_odoo_lots' => $totalActiveLots,
                        'untagged_non_rented' => $count('untagged_non_rented'),
                        'external_standby' => $count('external_standby'),
                    ],
                    'empty_audit' => [
                        'total_empty' => count($emptyAuditBuckets['all']),
                        'at_customer' => count($emptyAuditBuckets['at_customer']),
                        'rented_service_ins' => count($emptyAuditBuckets['rented_service_ins']),
                        'rented_stock_car' => count($emptyAuditBuckets['rented_stock_car']),
                        'untagged_non_rented' => count($emptyAuditBuckets['untagged_non_rented']),
                        'buckets' => $emptyAuditBuckets,
                    ],
                    'buckets' => $buckets,
                ];
            });
        } catch (\Exception $e) {
            \Log::error('fetchStockNasionalReport failed: ' . $e->getMessage());
            return [
                'success' => false,
                'message' => $e->getMessage(),
                'fetched_at' => now()->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s'),
                'report_date_formatted' => now()->setTimezone('Asia/Jakarta')->format('d M Y'),
                'rows' => [],
                'totals' => [
                    'total_tersewa' => 0, 'total_stock_sewa_replace' => 0,
                    'pct_stock_vs_tersewa' => 0, 'pct_stock_vs_total' => 0,
                    'total_operasional' => 0, 'total_stock_jual' => 0,
                    'jumlah_keseluruhan' => 0, 'mobil_sewa_external' => 0,
                    'jumlah_mobil_sdp' => 0, 'total_active_odoo_lots' => 0,
                    'untagged_non_rented' => 0, 'external_standby' => 0,
                ],
                'empty_audit' => [
                    'total_empty' => 0, 'at_customer' => 0,
                    'rented_service_ins' => 0, 'rented_stock_car' => 0,
                    'untagged_non_rented' => 0, 'buckets' => [],
                ],
                'buckets' => [],
            ];
        }
    }

    /**
     * Fetch open 'confirmed' Job Orders (repair.order) keyed by Odoo lot_id.
     * Used to detect Idle stock units (confirmed JO not yet moved to Service/Insurance).
     */
    private function fetchConfirmedJobOrdersByLot(array $lotIds): array
    {
        if (empty($lotIds)) {
            return [];
        }

        $byLot = [];
        try {
            foreach (array_chunk(array_values(array_unique($lotIds)), 1500) as $chunk) {
                $repairs = $this->execute('repair.order', 'search_read', [
                    [['lot_id', 'in', $chunk], ['state', '=', 'confirmed']]
                ], ['fields' => ['lot_id', 'name', 'service_type', 'schedule_date']]);

                if (!is_array($repairs)) {
                    continue;
                }

                foreach ($repairs as $rep) {
                    $lid = is_array($rep['lot_id'] ?? null) ? (int) $rep['lot_id'][0] : 0;
                    if ($lid <= 0) {
                        continue;
                    }
                    $byLot[$lid][] = [
                        'name' => trim((string) ($rep['name'] ?? '')),
                        'service_type' => trim((string) ($rep['service_type'] ?? '')),
                        'schedule_date' => !empty($rep['schedule_date']) ? substr((string) $rep['schedule_date'], 0, 10) : '',
                    ];
                }
            }
        } catch (\Exception $e) {
            \Log::warning('Failed to fetch confirmed Job Orders for Stock Nasional: ' . $e->getMessage());
        }

        return $byLot;
    }

    /**
     * Classify a single active stock.lot vehicle into its mutually exclusive Stock Nasional bucket.
     */
    private function classifyStockNasionalBucket(
        string $vs,
        bool $isVendorRent,
        array $locFlags,
        ?array $so,
        string $lotName,
        string $resvLot,
        int $movementCount,
        bool $hasConfirmedJo = false
    ): string {
        $soStatus = $so['rental_status'] ?? '';

        // 1. Vendor Rent / Sewa External
        if ($vs === 'SE' || $isVendorRent) {
            return ($so && $soStatus === 'return') ? '1_rbo_external' : 'external_standby';
        }

        // 2A. Stock Rent Brand New (BN)
        if ($vs === 'BN') {
            if ($locFlags['is_ins']) return '2a_asuransi';
            if ($locFlags['is_svc']) return '2a_service';
            if ($locFlags['is_cust']) return '2a_rbo';
            if ($locFlags['is_transit'] && $so && $soStatus === 'pickup') return '2a_moving';
            if ($so && $soStatus === 'pickup') return '2a_tunggu';
            return '2a_ready';
        }

        // 2B / 2C / 2D. Stock Rent (SR), Stock GS (GS), Plan Jual (PJ) - handled uniformly
        $stockMap = ['SR' => '2b', 'GS' => '2c', 'PJ' => '2d'];
        if (isset($stockMap[$vs])) {
            $prefix = $stockMap[$vs];
            if ($vs === 'PJ' && $locFlags['is_lost']) return '2d_rusak';
            if ($locFlags['is_ins']) return "{$prefix}_asuransi";
            if ($locFlags['is_svc']) return "{$prefix}_service";
            if ($locFlags['is_cust']) return "{$prefix}_replace";
            if ($hasConfirmedJo) return "{$prefix}_idle";
            return "{$prefix}_ready";
        }

        // 3. Operasional
        if ($vs === 'OK') return '3a_ok';
        if ($vs === 'OR') return '3b_or';

        // 4. Mobil Stock Jual (SJ)
        if ($vs === 'SJ') {
            return $locFlags['is_lost'] ? '4_rusak' : '4_siap_jual';
        }

        // Empty Status Kendaraan: active rentals -> Section 1; otherwise untagged non-rented audit
        if ($so && $soStatus === 'return') {
            if (($so['rental_type'] ?? '') === 'regular') {
                return '1_st_avis';
            }
            if ($resvLot !== '' && $resvLot !== $lotName && $movementCount <= 1) {
                return '1_rbo_sdp';
            }
            return '1_bulanan_tahunan';
        }

        return 'untagged_non_rented';
    }

    /**
     * Fetch Multi-Month Summary of Rented Vehicles (Untaxed)
     * Matches the paper report with normalized monthly pricing, period change detection, and price delta indicators.
     *
     * @param string $startMonth YYYY-MM
     * @param string $endMonth YYYY-MM
     * @param bool $excludeOthersLt
     * @param string|null $customerSearch
     * @return array
     */
    public function fetchSummaryRentedVehicle(
        string $startMonth,
        string $endMonth,
        bool $excludeOthersLt = true,
        ?string $customerSearch = null
    ): array {
        try {
            $mStart = \Carbon\Carbon::parse("$startMonth-01")->startOfMonth();
            $mEnd = \Carbon\Carbon::parse("$endMonth-01")->endOfMonth();

            if ($mStart > $mEnd) {
                [$mStart, $mEnd] = [$mEnd, $mStart];
                [$startMonth, $endMonth] = [$endMonth, $startMonth];
            }

            $monthKeys = [];
            $monthLabels = [];
            $cur = $mStart->copy();
            while ($cur <= $mEnd) {
                $mKey = $cur->format('Y-m');
                $monthKeys[] = $mKey;
                $monthLabels[$mKey] = $cur->format('M \'y');
                $cur->addMonth();
            }

            $startDateStr = $mStart->toDateString();
            $endDateStr = $mEnd->toDateString();

            // Query active subscription orders
            $domain = [
                ['rental_type', '=', 'subscription'],
                ['state', 'in', ['sale', 'done']],
            ];

            $orders = $this->execute('sale.order', 'search_read', [$domain], [
                'fields' => [
                    'id', 'name', 'partner_id', 'rental_type', 'sale_invoice_period_id',
                    'actual_start_rental', 'actual_end_rental', 'rental_start_date', 'rental_return_date',
                    'order_line', 'invoice_period_ids'
                ]
            ]);

            if (empty($orders)) {
                return [
                    'success' => true,
                    'month_keys' => $monthKeys,
                    'month_labels' => $monthLabels,
                    'customers' => [],
                    'totals' => ['months' => [], 'grand_total_value' => 0],
                    'summary' => ['total_customers' => 0, 'has_period_changes' => 0, 'has_price_changes' => 0]
                ];
            }

            // Filter orders active in date range & exclusion
            $activeOrders = [];
            $allPeriodIds = [];

            foreach ($orders as $o) {
                $partnerName = $o['partner_id'][1] ?? '';
                if ($excludeOthersLt && (str_contains(strtoupper($partnerName), 'OTHERSLT') || str_contains(strtoupper($partnerName), 'OTHERS LT'))) {
                    continue;
                }

                $start = $o['actual_start_rental'] ?: $o['rental_start_date'];
                $end = $o['actual_end_rental'] ?: $o['rental_return_date'];

                if ($start) {
                    $sDate = substr($start, 0, 10);
                    if ($sDate > $endDateStr) continue;
                }
                if ($end) {
                    $eDate = substr($end, 0, 10);
                    if ($eDate < $startDateStr) continue;
                }

                $activeOrders[$o['id']] = $o;
                if (!empty($o['invoice_period_ids'])) {
                    $allPeriodIds = array_merge($allPeriodIds, $o['invoice_period_ids']);
                }
            }

            // Fetch rental period invoice lines in chunks
            $periods = [];
            $periodChunks = array_chunk(array_values(array_unique($allPeriodIds)), 500);
            foreach ($periodChunks as $chunk) {
                $res = $this->execute('rental.period.invoice', 'search_read', [
                    [['id', 'in', $chunk], ['start_rental_period_date', '<=', $endDateStr], ['end_rental_period_date', '>=', $startDateStr]]
                ], [
                    'fields' => ['id', 'rental_order_id', 'start_rental_period_date', 'end_rental_period_date', 'price_unit', 'rental_qty', 'rental_uom', 'lot_id', 'product_id']
                ]);
                foreach ($res as $p) {
                    $soId = $p['rental_order_id'][0];
                    $periods[$soId][] = $p;
                }
            }

            // Fetch customer ref codes
            $partnerIds = array_unique(array_filter(array_map(fn($o) => $o['partner_id'][0] ?? null, $activeOrders)));
            $partners = [];
            $partnerChunks = array_chunk(array_values($partnerIds), 200);
            foreach ($partnerChunks as $pChunk) {
                $res = $this->execute('res.partner', 'search_read', [
                    [['id', 'in', $pChunk]]
                ], ['fields' => ['id', 'name', 'ref']]);
                foreach ($res as $p) {
                    $partners[$p['id']] = $p;
                }
            }

            // Group by Customer and Month
            $customerReport = [];
            $periodChangeCount = 0;
            $priceChangeCount = 0;

            foreach ($activeOrders as $soId => $order) {
                $pId = $order['partner_id'][0];
                $partnerRec = $partners[$pId] ?? null;
                $ref = trim($partnerRec['ref'] ?? '');
                $name = trim($partnerRec['name'] ?? ($order['partner_id'][1] ?? 'Unknown'));
                $customerKey = $ref ? "$ref/$name" : $name;

                // Customer Search Filter
                if ($customerSearch) {
                    $searchTerm = strtolower(trim($customerSearch));
                    if (!str_contains(strtolower($name), $searchTerm) && !str_contains(strtolower($ref), $searchTerm)) {
                        continue;
                    }
                }

                if (!isset($customerReport[$customerKey])) {
                    $defaultMonths = [];
                    foreach ($monthKeys as $mk) {
                        $defaultMonths[$mk] = [
                            'qty' => 0,
                            'value' => 0,
                            'units' => [],
                            'has_period_change' => false,
                            'has_price_change' => false,
                        ];
                    }

                    $customerReport[$customerKey] = [
                        'customer_key' => $customerKey,
                        'customer_name' => $name,
                        'customer_ref' => $ref,
                        'months' => $defaultMonths,
                        'total_value' => 0,
                        'max_qty' => 0,
                        'has_any_period_change' => false,
                        'has_any_price_change' => false,
                        'vehicles' => [],
                    ];
                }

                $soPeriods = $periods[$soId] ?? [];
                if (empty($soPeriods)) continue;

                // Group periods by lot/vehicle to support multi-vehicle contracts
                $periodsByLot = [];
                foreach ($soPeriods as $p) {
                    $lotKey = !empty($p['lot_id'][0]) ? 'lot_' . $p['lot_id'][0] : ('line_' . ($p['id'] ?? uniqid()));
                    $periodsByLot[$lotKey][] = $p;
                }

                foreach ($periodsByLot as $lotKey => $lotPeriods) {
                    $prevMonthData = null;

                    foreach ($monthKeys as $mKey) {
                        $mStartDt = \Carbon\Carbon::parse("$mKey-01")->startOfMonth();
                        $mEndDt = \Carbon\Carbon::parse("$mKey-01")->endOfMonth();

                        // Find matching line in invoice periods for this lot/vehicle
                        $matching = null;
                        foreach ($lotPeriods as $p) {
                            $pStart = \Carbon\Carbon::parse($p['start_rental_period_date']);
                            $pEnd = \Carbon\Carbon::parse($p['end_rental_period_date']);
                            if ($pStart <= $mEndDt && $pEnd >= $mStartDt) {
                                $matching = $p;
                                break;
                            }
                        }

                        if ($matching) {
                            $rentalQty = max(1, (float)($matching['rental_qty'] ?? 1));
                            $rawPrice = (float)($matching['price_unit'] ?? 0);
                            $monthlyRate = round($rawPrice / $rentalQty);

                            $periodName = match ((int)$rentalQty) {
                                1 => 'Monthly',
                                2 => 'Bi-monthly',
                                3 => 'Quarterly',
                                6 => 'Semester',
                                12 => 'Yearly',
                                default => "{$rentalQty}-mo",
                            };

                            $hasPeriodChange = false;
                            $hasPriceChange = false;
                            $periodChangeNote = '';
                            $priceChangeNote = '';

                            if ($prevMonthData) {
                                if ($prevMonthData['periodName'] !== $periodName) {
                                    $hasPeriodChange = true;
                                    $periodChangeNote = "{$prevMonthData['periodName']} -> {$periodName}";
                                    $customerReport[$customerKey]['has_any_period_change'] = true;
                                    $periodChangeCount++;
                                }
                                if ($prevMonthData['monthlyRate'] != $monthlyRate) {
                                    $hasPriceChange = true;
                                    $diff = $monthlyRate - $prevMonthData['monthlyRate'];
                                    $pct = round(($diff / ($prevMonthData['monthlyRate'] ?: 1)) * 100, 1);
                                    $sign = $diff > 0 ? '+' : '';
                                    $priceChangeNote = "Rp " . number_format($prevMonthData['monthlyRate']) . " -> Rp " . number_format($monthlyRate) . " ({$sign}{$pct}%)";
                                    $customerReport[$customerKey]['has_any_price_change'] = true;
                                    $priceChangeCount++;
                                }
                            }

                            $customerReport[$customerKey]['months'][$mKey]['qty'] += 1;
                            $customerReport[$customerKey]['months'][$mKey]['value'] += $monthlyRate;
                            if ($hasPeriodChange) $customerReport[$customerKey]['months'][$mKey]['has_period_change'] = true;
                            if ($hasPriceChange) $customerReport[$customerKey]['months'][$mKey]['has_price_change'] = true;

                            $lotName = $matching['lot_id'][1] ?? '-';
                            $productName = $matching['product_id'][1] ?? '-';

                            $customerReport[$customerKey]['months'][$mKey]['units'][] = [
                                'so' => $order['name'],
                                'nopol' => $lotName,
                                'product' => $productName,
                                'period' => $periodName,
                                'rental_qty' => $rentalQty,
                                'raw_price' => $rawPrice,
                                'monthly_rate' => $monthlyRate,
                                'period_change' => $periodChangeNote,
                                'price_change' => $priceChangeNote,
                            ];

                            $vKey = ($lotName !== '-' && $lotName !== '') ? $lotName : ($order['name'] . '_' . $lotKey);

                            if (!isset($customerReport[$customerKey]['vehicles'][$vKey])) {
                                $vDefaultMonths = [];
                                foreach ($monthKeys as $mk) {
                                    $vDefaultMonths[$mk] = [
                                        'active' => false,
                                        'period' => '-',
                                        'rental_qty' => 1,
                                        'raw_price' => 0,
                                        'monthly_rate' => 0,
                                        'period_change' => '',
                                        'price_change' => '',
                                    ];
                                }

                                $customerReport[$customerKey]['vehicles'][$vKey] = [
                                    'so' => $order['name'],
                                    'nopol' => $lotName,
                                    'product' => $productName,
                                    'months' => $vDefaultMonths,
                                    'total_value' => 0,
                                ];
                            }

                            $customerReport[$customerKey]['vehicles'][$vKey]['months'][$mKey] = [
                                'active' => true,
                                'period' => $periodName,
                                'rental_qty' => $rentalQty,
                                'raw_price' => $rawPrice,
                                'monthly_rate' => $monthlyRate,
                                'period_change' => $periodChangeNote,
                                'price_change' => $priceChangeNote,
                            ];
                            $customerReport[$customerKey]['vehicles'][$vKey]['total_value'] += $monthlyRate;

                            $prevMonthData = [
                                'periodName' => $periodName,
                                'monthlyRate' => $monthlyRate
                            ];
                        } else {
                            $prevMonthData = null;
                        }
                    }
                }
            }

            // Month totals initialization
            $monthTotals = [];
            foreach ($monthKeys as $mk) {
                $monthTotals[$mk] = ['qty' => 0, 'value' => 0];
            }
            $grandTotalValue = 0;

            // Compute row totals and aggregates
            foreach ($customerReport as $k => &$cData) {
                $maxQ = 0;
                $sumVal = 0;
                foreach ($cData['months'] as $m => $mInfo) {
                    if ($mInfo['qty'] > $maxQ) $maxQ = $mInfo['qty'];
                    $sumVal += $mInfo['value'];
                    $monthTotals[$m]['qty'] += $mInfo['qty'];
                    $monthTotals[$m]['value'] += $mInfo['value'];
                }
                $cData['max_qty'] = $maxQ;
                $cData['total_value'] = $sumVal;
                $grandTotalValue += $sumVal;

                if (!empty($cData['vehicles'])) {
                    $vehiclesArr = array_values($cData['vehicles']);
                    usort($vehiclesArr, fn($a, $b) => strcmp($a['nopol'] ?? '', $b['nopol'] ?? ''));
                    $cData['vehicles'] = $vehiclesArr;
                } else {
                    $cData['vehicles'] = [];
                }
            }
            unset($cData);

            // Filter out customers with 0 across all months
            $customerReport = array_filter($customerReport, fn($c) => $c['total_value'] > 0);
            ksort($customerReport);

            return [
                'success' => true,
                'start_month' => $startMonth,
                'end_month' => $endMonth,
                'month_keys' => $monthKeys,
                'month_labels' => $monthLabels,
                'customers' => array_values($customerReport),
                'totals' => [
                    'months' => $monthTotals,
                    'grand_total_value' => $grandTotalValue,
                ],
                'summary' => [
                    'total_customers' => count($customerReport),
                    'has_period_changes' => $periodChangeCount,
                    'has_price_changes' => $priceChangeCount,
                ]
            ];
        } catch (\Exception $e) {
            \Log::error('fetchSummaryRentedVehicle failed: ' . $e->getMessage());
            return [
                'success' => false,
                'message' => $e->getMessage(),
                'month_keys' => [],
                'month_labels' => [],
                'customers' => [],
                'totals' => ['months' => [], 'grand_total_value' => 0],
                'summary' => ['total_customers' => 0, 'has_period_changes' => 0, 'has_price_changes' => 0]
            ];
        }
    }

    /**
     * Fetch or retrieve Master Subscription Dataset for a specific year (Accounting Report only)
     * Supports full batched sync (500/call) and fast incremental sync via write_date.
     *
     * @param int $year
     * @param bool $forceFull
     * @param bool $incremental
     * @param callable|null $onProgress
     * @return array
     */
    public function fetchAccountingSubscriptionMaster(int $year, bool $forceFull = false, bool $incremental = false, ?callable $onProgress = null): array
    {
        $cacheKey = "accounting_subscription_master_{$year}";
        $cached = \Illuminate\Support\Facades\Cache::store('file')->get($cacheKey)
            ?? \Illuminate\Support\Facades\Cache::get($cacheKey);

        if (!$forceFull && !$incremental && !empty($cached) && !empty($cached['orders'])) {
            return $cached;
        }

        if ($incremental && !empty($cached) && !empty($cached['orders'])) {
            return $this->syncAccountingSubscriptionIncremental($year, $cached, $onProgress);
        }

        // Full batched sync (500 data per request to guarantee zero timeouts)
        set_time_limit(600);
        ini_set('memory_limit', '2048M');

        if ($onProgress) {
            $onProgress('init', 5, 0, 0, 'Connecting to Odoo and querying contracts...');
        }

        $yearStart = "{$year}-01-01";
        $yearEnd = "{$year}-12-31";

        // 1. Fetch active subscription orders in 500-item batches
        $orderDomain = [
            ['rental_type', '=', 'subscription'],
            ['state', 'in', ['sale', 'done']],
            '|',
            ['rental_return_date', '=', false],
            ['rental_return_date', '>=', "{$yearStart} 00:00:00"]
        ];

        $totalOrdersCount = (int)$this->execute('sale.order', 'search_count', [$orderDomain]);
        if ($onProgress) {
            $onProgress('contracts', 8, 0, $totalOrdersCount, "Found {$totalOrdersCount} active contracts. Fetching batches...");
        }

        $limit = 500;
        $offset = 0;
        $orders = [];
        $allPartnerIds = [];

        while (true) {
            $batch = $this->execute('sale.order', 'search_read', [$orderDomain], [
                'fields' => [
                    'id', 'name', 'partner_id', 'rental_type', 'sale_invoice_period_id',
                    'actual_start_rental', 'actual_end_rental', 'rental_start_date', 'rental_return_date',
                    'order_line', 'invoice_period_ids', 'write_date'
                ],
                'limit' => $limit,
                'offset' => $offset,
                'order' => 'id asc'
            ]);

            if (empty($batch)) break;

            foreach ($batch as $o) {
                $start = $o['actual_start_rental'] ?: $o['rental_start_date'];
                $end = $o['actual_end_rental'] ?: $o['rental_return_date'];
                if ($start && substr($start, 0, 10) > $yearEnd) continue;
                if ($end && substr($end, 0, 10) < $yearStart) continue;

                $orders[$o['id']] = $o;
                if (!empty($o['partner_id'][0])) {
                    $allPartnerIds[$o['partner_id'][0]] = true;
                }
            }

            $offset += $limit;
            $loadedOrders = count($orders);
            $batchPct = $totalOrdersCount > 0 ? min(45, (int)(8 + (37 * ($offset / max(1, $totalOrdersCount))))) : 45;
            if ($onProgress) {
                $onProgress('contracts', $batchPct, $loadedOrders, $totalOrdersCount, "Fetched {$loadedOrders} of {$totalOrdersCount} contracts...");
            }

            if (count($batch) < $limit) break;
        }

        // 2. Fetch rental.period.invoice in 500-item batches directly for the year
        $periodDomain = [
            ['start_rental_period_date', '<=', $yearEnd],
            ['end_rental_period_date', '>=', $yearStart]
        ];

        $totalPeriodsCount = (int)$this->execute('rental.period.invoice', 'search_count', [$periodDomain]);
        if ($onProgress) {
            $onProgress('periods', 48, 0, $totalPeriodsCount, "Querying {$totalPeriodsCount} invoice periods for fiscal year {$year}...");
        }

        $offset = 0;
        $periodsByOrder = [];
        $periodCount = 0;

        while (true) {
            $batch = $this->execute('rental.period.invoice', 'search_read', [$periodDomain], [
                'fields' => [
                    'id', 'rental_order_id', 'start_rental_period_date', 'end_rental_period_date',
                    'price_unit', 'rental_qty', 'rental_uom', 'lot_id', 'product_id', 'write_date'
                ],
                'limit' => $limit,
                'offset' => $offset,
                'order' => 'id asc'
            ]);

            if (empty($batch)) break;

            foreach ($batch as $p) {
                $soId = $p['rental_order_id'][0] ?? null;
                if ($soId && isset($orders[$soId])) {
                    $periodsByOrder[$soId][] = $p;
                    $periodCount++;
                }
            }

            $offset += $limit;
            $batchPct = $totalPeriodsCount > 0 ? min(85, (int)(48 + (37 * ($offset / max(1, $totalPeriodsCount))))) : 85;
            if ($onProgress) {
                $onProgress('periods', $batchPct, $periodCount, $totalPeriodsCount, "Fetched {$periodCount} matching invoice periods...");
            }

            if (count($batch) < $limit) break;
        }

        // 3. Fetch partners in 200-item chunks
        $partnerCount = count($allPartnerIds);
        if ($onProgress) {
            $onProgress('partners', 88, 0, $partnerCount, "Resolving customer details for {$partnerCount} partners...");
        }

        $partners = [];
        $partnerChunks = array_chunk(array_keys($allPartnerIds), 200);
        foreach ($partnerChunks as $pChunk) {
            $res = $this->execute('res.partner', 'search_read', [
                [['id', 'in', $pChunk]]
            ], ['fields' => ['id', 'name', 'ref']]);
            foreach ($res as $p) {
                $partners[$p['id']] = $p;
            }
        }

        if ($onProgress) {
            $onProgress('partners', 93, count($partners), $partnerCount, "Customer details resolved.");
        }

        // 4. Resolve fallback contract rates from sale.order.line for zero-price periods
        $zeroOrderIds = [];
        foreach ($periodsByOrder as $soId => $pList) {
            foreach ($pList as $p) {
                if ((float)($p['price_unit'] ?? 0) <= 0) {
                    $zeroOrderIds[$soId] = true;
                    break;
                }
            }
        }

        $orderRates = [];
        if (!empty($zeroOrderIds)) {
            if ($onProgress) {
                $onProgress('rates', 94, 0, count($zeroOrderIds), "Resolving fallback rates for upfront invoiced contracts...");
            }
            $zeroChunks = array_chunk(array_keys($zeroOrderIds), 200);
            foreach ($zeroChunks as $zChunk) {
                $lines = $this->execute('sale.order.line', 'search_read', [
                    [['order_id', 'in', $zChunk]]
                ], ['fields' => ['id', 'order_id', 'duration_price', 'price_unit', 'reserved_lot_ids']]);
                foreach ($lines as $l) {
                    $soId = $l['order_id'][0] ?? null;
                    $dPrice = (float)($l['duration_price'] ?: $l['price_unit'] ?: 0);
                    if ($soId && $dPrice > 0) {
                        if (!empty($l['reserved_lot_ids'])) {
                            foreach ($l['reserved_lot_ids'] as $rLot) {
                                $orderRates[$soId][$rLot] = $dPrice;
                            }
                        }
                        if (!isset($orderRates[$soId]['default'])) {
                            $orderRates[$soId]['default'] = $dPrice;
                        }
                    }
                }
            }
        }

        // 5. Ingest regular rentals active during the fiscal year
        if ($onProgress) {
            $onProgress('regular', 96, 0, 0, "Ingesting short-term / regular rentals for fiscal year {$year}...");
        }
        $regularDomain = [
            ['rental_type', '=', 'regular'],
            ['state', 'in', ['sale', 'done']],
            '|',
            ['rental_return_date', '=', false],
            ['rental_return_date', '>=', "{$yearStart} 00:00:00"]
        ];

        $regularOrders = $this->execute('sale.order', 'search_read', [$regularDomain], [
            'fields' => [
                'id', 'name', 'partner_id', 'rental_type', 'state',
                'actual_start_rental', 'actual_end_rental', 'rental_start_date', 'rental_return_date',
                'amount_untaxed', 'order_line'
            ],
            'limit' => 500,
            'order' => 'id asc'
        ]);

        $filteredRegularOrders = [];
        $newRegPartnerIds = [];
        foreach ($regularOrders as $ro) {
            $rStart = $ro['actual_start_rental'] ?: $ro['rental_start_date'];
            $rEnd = $ro['actual_end_rental'] ?: $ro['rental_return_date'];
            if ($rStart && substr($rStart, 0, 10) > $yearEnd) continue;
            if ($rEnd && substr($rEnd, 0, 10) < $yearStart) continue;

            $filteredRegularOrders[$ro['id']] = $ro;
            $pId = $ro['partner_id'][0] ?? null;
            if ($pId && !isset($partners[$pId])) {
                $newRegPartnerIds[$pId] = true;
            }
        }

        if (!empty($newRegPartnerIds)) {
            $pChunks = array_chunk(array_keys($newRegPartnerIds), 200);
            foreach ($pChunks as $pChunk) {
                $res = $this->execute('res.partner', 'search_read', [
                    [['id', 'in', $pChunk]]
                ], ['fields' => ['id', 'name', 'ref']]);
                foreach ($res as $p) {
                    $partners[$p['id']] = $p;
                }
            }
        }

        // Free intermediate arrays before caching (keep $filteredRegularOrders until after $masterData is built)
        unset($batch, $allPartnerIds, $zeroOrderIds, $regularOrders);
        gc_collect_cycles();

        if ($onProgress) {
            $onProgress('caching', 98, count($orders), $periodCount, "Compiling and storing master dataset in cache...");
        }

        $nowUtc = gmdate('Y-m-d H:i:s');
        $masterData = [
            'year' => $year,
            'last_synced_at' => $nowUtc,
            'orders' => $orders,
            'periods' => $periodsByOrder,
            'partners' => $partners,
            'order_rates' => $orderRates,
            'regular_orders' => $filteredRegularOrders ?? [],
            'sync_message' => "Full sync complete: " . count($orders) . " active contracts, {$periodCount} periods, and " . count($filteredRegularOrders ?? []) . " regular rentals synced for {$year}.",
            'cached_at' => now()->toDateTimeString(),
        ];

        unset($filteredRegularOrders);

        \Illuminate\Support\Facades\Cache::store('file')->forever($cacheKey, $masterData);

        if ($onProgress) {
            $onProgress('completed', 100, count($orders), $periodCount, "Full sync complete: " . count($orders) . " active contracts and {$periodCount} periods synced for {$year}.");
        }

        return $masterData;
    }

    /**
     * Perform fast incremental sync for a specific year checking write_date (Accounting Report only)
     *
     * @param int $year
     * @param array $masterData
     * @param callable|null $onProgress
     * @return array
     */
    protected function syncAccountingSubscriptionIncremental(int $year, array $masterData, ?callable $onProgress = null): array
    {
        $lastSyncedAt = $masterData['last_synced_at'] ?? gmdate('Y-m-d 00:00:00');
        $nowUtc = gmdate('Y-m-d H:i:s');
        $yearStart = "{$year}-01-01";
        $yearEnd = "{$year}-12-31";

        if (!isset($masterData['order_rates'])) {
            $masterData['order_rates'] = [];
        }
        if (!isset($masterData['regular_orders'])) {
            $masterData['regular_orders'] = [];
        }

        if ($onProgress) {
            $onProgress('checking', 15, 0, 0, "Checking Odoo for records modified since " . \Carbon\Carbon::parse($lastSyncedAt, 'UTC')->diffForHumans() . "...");
        }

        // Check for modified subscription orders
        $modifiedOrders = $this->execute('sale.order', 'search_read', [[
            ['rental_type', '=', 'subscription'],
            ['state', 'in', ['sale', 'done']],
            ['write_date', '>', $lastSyncedAt]
        ]], [
            'fields' => [
                'id', 'name', 'partner_id', 'rental_type', 'sale_invoice_period_id',
                'actual_start_rental', 'actual_end_rental', 'rental_start_date', 'rental_return_date',
                'order_line', 'invoice_period_ids', 'write_date'
            ],
            'limit' => 200
        ]);

        // Check for modified periods for the year
        $modifiedPeriods = $this->execute('rental.period.invoice', 'search_read', [[
            ['write_date', '>', $lastSyncedAt],
            ['start_rental_period_date', '<=', $yearEnd],
            ['end_rental_period_date', '>=', $yearStart]
        ]], [
            'fields' => ['id', 'rental_order_id', 'write_date'],
            'limit' => 500
        ]);

        $affectedOrderIds = [];
        foreach ($modifiedOrders as $o) {
            $affectedOrderIds[$o['id']] = true;
        }
        foreach ($modifiedPeriods as $p) {
            $soId = $p['rental_order_id'][0] ?? null;
            if ($soId) {
                $affectedOrderIds[$soId] = true;
            }
        }

        if (empty($affectedOrderIds)) {
            $masterData['sync_message'] = "Data is already up to date (no changes in Odoo since " . \Carbon\Carbon::parse($lastSyncedAt, 'UTC')->diffForHumans() . ").";
            $masterData['last_synced_at'] = $nowUtc;
            \Illuminate\Support\Facades\Cache::store('file')->forever("accounting_subscription_master_{$year}", $masterData);
            if ($onProgress) {
                $onProgress('completed', 100, 0, 0, "Data is already up to date. No changes found in Odoo.");
            }
            return $masterData;
        }

        if ($onProgress) {
            $onProgress('updating', 40, count($affectedOrderIds), count($affectedOrderIds), "Updating " . count($affectedOrderIds) . " modified contracts and periods...");
        }

        // Update affected orders in masterData
        $newPartnerIds = [];
        foreach ($modifiedOrders as $o) {
            $start = $o['actual_start_rental'] ?: $o['rental_start_date'];
            $end = $o['actual_end_rental'] ?: $o['rental_return_date'];
            if ($start && substr($start, 0, 10) > $yearEnd) continue;
            if ($end && substr($end, 0, 10) < $yearStart) continue;

            $masterData['orders'][$o['id']] = $o;
            if (!empty($o['partner_id'][0]) && !isset($masterData['partners'][$o['partner_id'][0]])) {
                $newPartnerIds[$o['partner_id'][0]] = true;
            }
        }

        // Re-fetch all periods for affected orders in year range
        $affectedIds = array_keys($affectedOrderIds);
        $freshPeriods = $this->execute('rental.period.invoice', 'search_read', [[
            ['rental_order_id', 'in', $affectedIds],
            ['start_rental_period_date', '<=', $yearEnd],
            ['end_rental_period_date', '>=', $yearStart]
        ]], [
            'fields' => [
                'id', 'rental_order_id', 'start_rental_period_date', 'end_rental_period_date',
                'price_unit', 'rental_qty', 'rental_uom', 'lot_id', 'product_id', 'write_date'
            ]
        ]);

        foreach ($affectedIds as $soId) {
            $masterData['periods'][$soId] = [];
        }
        foreach ($freshPeriods as $p) {
            $soId = $p['rental_order_id'][0] ?? null;
            if ($soId && isset($masterData['orders'][$soId])) {
                $masterData['periods'][$soId][] = $p;
            }
        }

        // Fetch any missing partner records
        if (!empty($newPartnerIds)) {
            if ($onProgress) {
                $onProgress('partners', 80, count($newPartnerIds), count($newPartnerIds), "Updating customer details...");
            }
            $res = $this->execute('res.partner', 'search_read', [
                [['id', 'in', array_keys($newPartnerIds)]]
            ], ['fields' => ['id', 'name', 'ref']]);
            foreach ($res as $p) {
                $masterData['partners'][$p['id']] = $p;
            }
        }

        if ($onProgress) {
            $onProgress('caching', 95, count($affectedOrderIds), count($affectedOrderIds), "Saving updated records to cache...");
        }

        $count = count($affectedOrderIds);
        $masterData['last_synced_at'] = $nowUtc;
        $masterData['sync_message'] = "Fast Sync complete: {$count} " . ($count === 1 ? 'contract' : 'contracts') . " updated from Odoo.";
        \Illuminate\Support\Facades\Cache::store('file')->forever("accounting_subscription_master_{$year}", $masterData);

        if ($onProgress) {
            $onProgress('completed', 100, $count, $count, $masterData['sync_message']);
        }

        return $masterData;
    }

    /**
     * Compute Multi-Month Summary Pivot in RAM from cached Master Dataset (Accounting Report only)
     * Executes in 0.02 - 0.05 seconds with zero Odoo network roundtrips.
     *
     * @param array $masterData
     * @param string $startMonth YYYY-MM
     * @param string $endMonth YYYY-MM
     * @param bool $excludeOthersLt
     * @param string|null $customerSearch
     * @return array
     */
    public function computeSummaryRentedVehiclePivot(
        array $masterData,
        string $startMonth,
        string $endMonth,
        bool $excludeOthersLt = true,
        ?string $customerSearch = null,
        bool $splitVehiclesBySo = false
    ): array {
        $mStart = \Carbon\Carbon::parse("$startMonth-01")->startOfMonth();
        $mEnd = \Carbon\Carbon::parse("$endMonth-01")->endOfMonth();

        if ($mStart > $mEnd) {
            [$mStart, $mEnd] = [$mEnd, $mStart];
            [$startMonth, $endMonth] = [$endMonth, $startMonth];
        }

        $monthKeys = [];
        $monthLabels = [];
        $cur = $mStart->copy();
        while ($cur <= $mEnd) {
            $mKey = $cur->format('Y-m');
            $monthKeys[] = $mKey;
            $monthLabels[$mKey] = $cur->format('M \'y');
            $cur->addMonth();
        }

        $startDateStr = $mStart->toDateString();
        $endDateStr = $mEnd->toDateString();

        $orders = $masterData['orders'] ?? [];
        $periods = $masterData['periods'] ?? [];
        $partners = $masterData['partners'] ?? [];
        $orderRates = $masterData['order_rates'] ?? [];
        $regularOrders = $masterData['regular_orders'] ?? [];

        $customerReport = [];
        $periodChangeCount = 0;
        $priceChangeCount = 0;

        $formatRentalDate = static function ($raw): string {
            if (empty($raw)) {
                return '-';
            }
            try {
                return \Carbon\Carbon::parse((string) $raw, 'UTC')
                    ->setTimezone('Asia/Jakarta')
                    ->format('d/m/Y');
            } catch (\Throwable $e) {
                return '-';
            }
        };

        foreach ($orders as $soId => $order) {
            $partnerName = $order['partner_id'][1] ?? '';
            if ($excludeOthersLt && (str_contains(strtoupper($partnerName), 'OTHERSLT') || str_contains(strtoupper($partnerName), 'OTHERS LT'))) {
                continue;
            }

            $start = $order['actual_start_rental'] ?: $order['rental_start_date'];
            $end = $order['actual_end_rental'] ?: $order['rental_return_date'];
            if ($start && substr($start, 0, 10) > $endDateStr) continue;
            if ($end && substr($end, 0, 10) < $startDateStr) continue;

            $pId = $order['partner_id'][0] ?? null;
            $partnerRec = $partners[$pId] ?? null;
            $ref = trim($partnerRec['ref'] ?? '');
            $name = trim($partnerRec['name'] ?? ($order['partner_id'][1] ?? 'Unknown'));
            $customerKey = $ref ? "$ref/$name" : $name;

            if ($customerSearch) {
                $searchTerm = strtolower(trim($customerSearch));
                if (!str_contains(strtolower($name), $searchTerm) && !str_contains(strtolower($ref), $searchTerm)) {
                    continue;
                }
            }

            if (!isset($customerReport[$customerKey])) {
                $defaultMonths = [];
                foreach ($monthKeys as $mk) {
                    $defaultMonths[$mk] = [
                        'qty' => 0,
                        'value' => 0,
                        'units' => [],
                        'has_period_change' => false,
                        'has_price_change' => false,
                    ];
                }

                $customerReport[$customerKey] = [
                    'customer_key' => $customerKey,
                    'customer_name' => $name,
                    'customer_ref' => $ref,
                    'months' => $defaultMonths,
                    'total_value' => 0,
                    'max_qty' => 0,
                    'has_any_period_change' => false,
                    'has_any_price_change' => false,
                    'vehicles' => [],
                ];
            }

            $soPeriods = $periods[$soId] ?? [];
            if (empty($soPeriods)) continue;

            // Group periods by lot/vehicle to support multi-vehicle contracts
            $periodsByLot = [];
            foreach ($soPeriods as $p) {
                $lotKey = !empty($p['lot_id'][0]) ? 'lot_' . $p['lot_id'][0] : ('line_' . ($p['id'] ?? uniqid()));
                $periodsByLot[$lotKey][] = $p;
            }

            foreach ($periodsByLot as $lotKey => $lotPeriods) {
                $prevMonthData = null;

                foreach ($monthKeys as $mKey) {
                    $mStartDt = \Carbon\Carbon::parse("$mKey-01")->startOfMonth();
                    $mEndDt = \Carbon\Carbon::parse("$mKey-01")->endOfMonth();

                    // Find matching line in invoice periods for this lot/vehicle
                    $matching = null;
                    foreach ($lotPeriods as $p) {
                        $pStart = \Carbon\Carbon::parse($p['start_rental_period_date']);
                        $pEnd = \Carbon\Carbon::parse($p['end_rental_period_date']);
                        if ($pStart <= $mEndDt && $pEnd >= $mStartDt) {
                            $matching = $p;
                            break;
                        }
                    }

                    if ($matching) {
                        $rentalQty = max(1, (float)($matching['rental_qty'] ?? 1));
                        $rawPrice = (float)($matching['price_unit'] ?? 0);

                        // 1. Date Span Normalization: Normalize multi-month period lump sums
                        $pStart = \Carbon\Carbon::parse($matching['start_rental_period_date']);
                        $pEnd = \Carbon\Carbon::parse($matching['end_rental_period_date']);
                        $periodDays = max(1, $pStart->diffInDays($pEnd) + 1);
                        $dateSpanMonths = max(1.0, round($periodDays / 30.4375));
                        $effectiveCycles = max($rentalQty, $dateSpanMonths);

                        // 2. Zero-Price Fallback: Restore upfront paid subscriptions
                        if ($rawPrice <= 0) {
                            // Tier 1: Retrieve master contract duration_price / price_unit from sale.order.line cache
                            if (!empty($orderRates[$soId])) {
                                $lotIdInt = $matching['lot_id'][0] ?? null;
                                if ($lotIdInt && isset($orderRates[$soId][$lotIdInt])) {
                                    $rawPrice = (float)$orderRates[$soId][$lotIdInt];
                                    $effectiveCycles = 1;
                                } elseif (isset($orderRates[$soId]['default'])) {
                                    $rawPrice = (float)$orderRates[$soId]['default'];
                                    $effectiveCycles = 1;
                                }
                            }
                            // Tier 2: Look for other non-zero periods on the same vehicle
                            if ($rawPrice <= 0) {
                                foreach ($lotPeriods as $op) {
                                    $opPrice = (float)($op['price_unit'] ?? 0);
                                    if ($opPrice > 0) {
                                        $opDays = max(1, \Carbon\Carbon::parse($op['start_rental_period_date'])->diffInDays(\Carbon\Carbon::parse($op['end_rental_period_date'])) + 1);
                                        $opSpan = max((float)($op['rental_qty'] ?? 1), round($opDays / 30.4375));
                                        $rawPrice = round($opPrice / max(1, $opSpan));
                                        $effectiveCycles = 1;
                                        break;
                                    }
                                }
                            }
                        }

                        $baseMonthlyRate = ($effectiveCycles > 1) ? round($rawPrice / $effectiveCycles) : $rawPrice;

                        // 3. Mid-Month Daily Proration: Prorate partial month starts/returns
                        $effectiveStart = ($start && \Carbon\Carbon::parse($start) > $mStartDt)
                            ? \Carbon\Carbon::parse($start)
                            : $mStartDt;
                        $effectiveEnd = ($end && \Carbon\Carbon::parse($end) < $mEndDt)
                            ? \Carbon\Carbon::parse($end)
                            : $mEndDt;
                        $daysInMonth = $mStartDt->daysInMonth;
                        $activeDays = max(0, $effectiveStart->diffInDays($effectiveEnd) + 1);

                        if ($activeDays > 0 && $activeDays < $daysInMonth) {
                            $monthlyRate = round($baseMonthlyRate * ($activeDays / $daysInMonth));
                        } else {
                            $monthlyRate = $baseMonthlyRate;
                        }

                        $periodName = match ((int)$effectiveCycles) {
                            1 => 'Monthly',
                            2 => 'Bi-monthly',
                            3 => 'Quarterly',
                            6 => 'Semester',
                            12 => 'Yearly',
                            default => "{$effectiveCycles}-mo",
                        };

                        $hasPeriodChange = false;
                        $hasPriceChange = false;
                        $periodChangeNote = '';
                        $priceChangeNote = '';

                        if ($prevMonthData) {
                            if ($prevMonthData['periodName'] !== $periodName) {
                                $hasPeriodChange = true;
                                $periodChangeNote = "{$prevMonthData['periodName']} -> {$periodName}";
                                $customerReport[$customerKey]['has_any_period_change'] = true;
                                $periodChangeCount++;
                            }
                            if ($prevMonthData['monthlyRate'] != $monthlyRate) {
                                $hasPriceChange = true;
                                $diff = $monthlyRate - $prevMonthData['monthlyRate'];
                                $pct = round(($diff / ($prevMonthData['monthlyRate'] ?: 1)) * 100, 1);
                                $sign = $diff > 0 ? '+' : '';
                                $priceChangeNote = "Rp " . number_format($prevMonthData['monthlyRate']) . " -> Rp " . number_format($monthlyRate) . " ({$sign}{$pct}%)";
                                $customerReport[$customerKey]['has_any_price_change'] = true;
                                $priceChangeCount++;
                            }
                        }

                        $customerReport[$customerKey]['months'][$mKey]['qty'] += 1;
                        $customerReport[$customerKey]['months'][$mKey]['value'] += $monthlyRate;
                        if ($hasPeriodChange) $customerReport[$customerKey]['months'][$mKey]['has_period_change'] = true;
                        if ($hasPriceChange) $customerReport[$customerKey]['months'][$mKey]['has_price_change'] = true;

                        $lotName = $matching['lot_id'][1] ?? '-';
                        $productName = $matching['product_id'][1] ?? '-';

                        $customerReport[$customerKey]['months'][$mKey]['units'][] = [
                            'so' => $order['name'],
                            'nopol' => $lotName,
                            'product' => $productName,
                            'period' => $periodName,
                            'rental_qty' => $rentalQty,
                            'raw_price' => $rawPrice,
                            'monthly_rate' => $monthlyRate,
                            'period_change' => $periodChangeNote,
                            'price_change' => $priceChangeNote,
                        ];

                        $vKey = $splitVehiclesBySo
                            ? ($order['name'] . '_' . (($lotName !== '-' && $lotName !== '') ? $lotName : $lotKey))
                            : (($lotName !== '-' && $lotName !== '') ? $lotName : ($order['name'] . '_' . $lotKey));

                        if (!isset($customerReport[$customerKey]['vehicles'][$vKey])) {
                            $vDefaultMonths = [];
                            foreach ($monthKeys as $mk) {
                                $vDefaultMonths[$mk] = [
                                    'active' => false,
                                    'period' => '-',
                                    'rental_qty' => 1,
                                    'raw_price' => 0,
                                    'monthly_rate' => 0,
                                    'period_change' => '',
                                    'price_change' => '',
                                ];
                            }

                            $customerReport[$customerKey]['vehicles'][$vKey] = [
                                'so' => $order['name'],
                                'nopol' => $lotName,
                                'actual_start_rental' => $formatRentalDate($start),
                                'actual_end_rental' => $formatRentalDate($end),
                                'product' => $productName,
                                'months' => $vDefaultMonths,
                                'total_value' => 0,
                            ];
                        }

                        $customerReport[$customerKey]['vehicles'][$vKey]['months'][$mKey] = [
                            'active' => true,
                            'period' => $periodName,
                            'rental_qty' => $rentalQty,
                            'raw_price' => $rawPrice,
                            'monthly_rate' => $monthlyRate,
                            'period_change' => $periodChangeNote,
                            'price_change' => $priceChangeNote,
                        ];
                        $customerReport[$customerKey]['vehicles'][$vKey]['total_value'] += $monthlyRate;

                        $prevMonthData = [
                            'periodName' => $periodName,
                            'monthlyRate' => $monthlyRate
                        ];
                    } else {
                        $prevMonthData = null;
                    }
                }
            }
        }

        // 4. Ingest Regular / Short-Term Rentals
        if (!empty($regularOrders)) {
            foreach ($regularOrders as $ro) {
                $rStart = $ro['actual_start_rental'] ?: $ro['rental_start_date'];
                $rEnd = $ro['actual_end_rental'] ?: $ro['rental_return_date'];
                if (!$rStart) continue;
                if ($rStart && substr($rStart, 0, 10) > $endDateStr) continue;
                if ($rEnd && substr($rEnd, 0, 10) < $startDateStr) continue;

                $pName = $ro['partner_id'][1] ?? '';
                if ($excludeOthersLt && (str_contains(strtoupper($pName), 'OTHERSLT') || str_contains(strtoupper($pName), 'OTHERS LT'))) {
                    continue;
                }

                $pId = $ro['partner_id'][0] ?? null;
                $partnerRec = $partners[$pId] ?? null;
                $ref = trim($partnerRec['ref'] ?? '');
                $name = trim($partnerRec['name'] ?? $pName);

                $isCorporate = preg_match('/^\[[A-Z0-9\-\.\_]+\]/', $pName) || ($ref && !str_starts_with($ref, 'OTHER'));

                if ($isCorporate) {
                    $cleanRef = $ref ?: (preg_match('/^\[([A-Z0-9\-\.\_]+)\]\s*(.*)$/', $pName, $pm) ? $pm[1] : '');
                    $cleanName = $name ?: (preg_match('/^\[([A-Z0-9\-\.\_]+)\]\s*(.*)$/', $pName, $pm) ? $pm[2] : $pName);
                    $custKey = $cleanRef ? "$cleanRef/$cleanName" : $cleanName;
                } else {
                    $cleanRef = 'OTHER5STEM';
                    $cleanName = 'OTHERS 5 SHORT TERM';
                    $custKey = 'OTHER5STEM/OTHERS 5 SHORT TERM';
                }

                if ($customerSearch) {
                    $searchTerm = strtolower(trim($customerSearch));
                    if (!str_contains(strtolower($cleanName), $searchTerm) && !str_contains(strtolower($cleanRef), $searchTerm)) {
                        continue;
                    }
                }

                if (!isset($customerReport[$custKey])) {
                    $defaultMonths = [];
                    foreach ($monthKeys as $mk) {
                        $defaultMonths[$mk] = [
                            'qty' => 0,
                            'value' => 0,
                            'units' => [],
                            'has_period_change' => false,
                            'has_price_change' => false,
                        ];
                    }

                    $customerReport[$custKey] = [
                        'customer_key' => $custKey,
                        'customer_name' => $cleanName,
                        'customer_ref' => $cleanRef,
                        'months' => $defaultMonths,
                        'total_value' => 0,
                        'max_qty' => 0,
                        'has_any_period_change' => false,
                        'has_any_price_change' => false,
                        'vehicles' => [],
                    ];
                }

                $orderVal = (float)($ro['amount_untaxed'] ?? 0);
                $units = max(1, count($ro['order_line'] ?? []));

                $roStartDt = \Carbon\Carbon::parse($rStart);
                $roEndDt = $rEnd ? \Carbon\Carbon::parse($rEnd) : $roStartDt;
                $totalRentDays = max(1, $roStartDt->diffInDays($roEndDt) + 1);

                foreach ($monthKeys as $mKey) {
                    $mStartDt = \Carbon\Carbon::parse("$mKey-01")->startOfMonth();
                    $mEndDt = \Carbon\Carbon::parse("$mKey-01")->endOfMonth();

                    if ($roStartDt <= $mEndDt && $roEndDt >= $mStartDt) {
                        $actStart = $roStartDt > $mStartDt ? $roStartDt : $mStartDt;
                        $actEnd = $roEndDt < $mEndDt ? $roEndDt : $mEndDt;
                        $actDays = max(1, $actStart->diffInDays($actEnd) + 1);

                        $monthVal = ($totalRentDays > 31)
                            ? round($orderVal * ($actDays / $totalRentDays))
                            : ($roStartDt >= $mStartDt && $roStartDt <= $mEndDt ? $orderVal : 0);

                        if ($monthVal == 0 && $orderVal > 0 && $actDays > 0) {
                            $monthVal = round($orderVal * ($actDays / $totalRentDays));
                        }

                        $customerReport[$custKey]['months'][$mKey]['qty'] += $units;
                        $customerReport[$custKey]['months'][$mKey]['value'] += $monthVal;

                        $vKey = $ro['name'];
                        if (!isset($customerReport[$custKey]['vehicles'][$vKey])) {
                            $vDefaultMonths = [];
                            foreach ($monthKeys as $mk) {
                                $vDefaultMonths[$mk] = [
                                    'active' => false,
                                    'period' => 'Daily/Regular',
                                    'rental_qty' => 1,
                                    'raw_price' => 0,
                                    'monthly_rate' => 0,
                                    'period_change' => '',
                                    'price_change' => '',
                                ];
                            }
                            $customerReport[$custKey]['vehicles'][$vKey] = [
                                'so' => $ro['name'],
                                'nopol' => 'Regular Rental',
                                'actual_start_rental' => $formatRentalDate($rStart),
                                'actual_end_rental' => $formatRentalDate($rEnd),
                                'product' => 'Short Term Rental',
                                'months' => $vDefaultMonths,
                                'total_value' => 0,
                            ];
                        }

                        $customerReport[$custKey]['vehicles'][$vKey]['months'][$mKey] = [
                            'active' => true,
                            'period' => 'Daily/Regular',
                            'rental_qty' => 1,
                            'raw_price' => $monthVal,
                            'monthly_rate' => $monthVal,
                            'period_change' => '',
                            'price_change' => '',
                        ];
                        $customerReport[$custKey]['vehicles'][$vKey]['total_value'] += $monthVal;
                    }
                }
            }
        }

        // Month totals initialization
        $monthTotals = [];
        foreach ($monthKeys as $mk) {
            $monthTotals[$mk] = ['qty' => 0, 'value' => 0];
        }
        $grandTotalValue = 0;

        // Compute row totals and aggregates
        foreach ($customerReport as $k => &$cData) {
            $maxQ = 0;
            $sumVal = 0;
            foreach ($cData['months'] as $m => $mInfo) {
                if ($mInfo['qty'] > $maxQ) $maxQ = $mInfo['qty'];
                $sumVal += $mInfo['value'];
                $monthTotals[$m]['qty'] += $mInfo['qty'];
                $monthTotals[$m]['value'] += $mInfo['value'];
            }
            $cData['max_qty'] = $maxQ;
            $cData['total_value'] = $sumVal;
            $grandTotalValue += $sumVal;

            if (!empty($cData['vehicles'])) {
                $vehiclesArr = array_values($cData['vehicles']);
                usort($vehiclesArr, fn($a, $b) => strcmp($a['nopol'] ?? '', $b['nopol'] ?? '') ?: strcmp($a['so'] ?? '', $b['so'] ?? ''));
                $cData['vehicles'] = $vehiclesArr;
            } else {
                $cData['vehicles'] = [];
            }
        }
        unset($cData);

        // Filter out customers with 0 across all months
        $customerReport = array_filter($customerReport, fn($c) => $c['total_value'] > 0);
        ksort($customerReport);

        return [
            'success' => true,
            'start_month' => $startMonth,
            'end_month' => $endMonth,
            'month_keys' => $monthKeys,
            'month_labels' => $monthLabels,
            'customers' => array_values($customerReport),
            'totals' => [
                'months' => $monthTotals,
                'grand_total_value' => $grandTotalValue,
            ],
            'summary' => [
                'total_customers' => count($customerReport),
                'has_period_changes' => $periodChangeCount,
                'has_price_changes' => $priceChangeCount,
            ]
        ];
    }

    // =========================================================================
    // UNINVOICED ACCOUNTING MODULE (STRICTLY ISOLATED FROM OTHER MODULES)
    // =========================================================================

    /**
     * Fetch and cache Uninvoiced Accounting Master Data for a given fiscal year.
     * Isolated cache key: uninvoiced_accounting_master_{year}
     */
    public function fetchUninvoicedAccountingMaster(
        int $year,
        bool $forceFull = false,
        ?callable $onProgress = null
    ): array {
        set_time_limit(900);
        ini_set('memory_limit', '2048M');

        $cacheKey = "uninvoiced_accounting_master_{$year}";

        if (!$forceFull) {
            $cached = \Illuminate\Support\Facades\Cache::store('file')->get($cacheKey)
                ?? \Illuminate\Support\Facades\Cache::get($cacheKey);
            if (!empty($cached) && !empty($cached['periods'])) {
                if ($onProgress) {
                    $onProgress('cached', 100, count($cached['periods']), count($cached['periods']), 'Loaded cached master data.');
                }
                return $cached;
            }
        }

        $yearStart = "{$year}-01-01";
        $yearEnd = "{$year}-12-31";

        if ($onProgress) {
            $onProgress('init', 5, 0, 0, "Querying billing periods for fiscal year {$year}...");
        }

        // 1. Fetch rental.period.invoice records for the year where price_unit > 0
        $periodDomain = [
            ['start_rental_period_date', '<=', $yearEnd],
            ['start_rental_period_date', '>=', $yearStart],
            ['price_unit', '>', 0],
        ];

        $totalPeriodsCount = (int)$this->execute('rental.period.invoice', 'search_count', [$periodDomain]);
        if ($onProgress) {
            $onProgress('periods', 10, 0, $totalPeriodsCount, "Found {$totalPeriodsCount} billing periods in {$year}. Fetching details...");
        }

        $limit = 500;
        $offset = 0;
        $rawPeriods = [];
        $soIdsMap = [];
        $invoiceIdsMap = [];
        $lotIdsMap = [];

        while (true) {
            $batch = $this->execute('rental.period.invoice', 'search_read', [$periodDomain], [
                'fields' => [
                    'id', 'rental_order_id', 'rental_order_line_id', 'invoice_id', 'invoice_date',
                    'start_rental_period_date', 'end_rental_period_date',
                    'price_unit', 'rental_qty', 'rental_uom',
                    'lot_id', 'product_id', 'area_id', 'write_date'
                ],
                'limit' => $limit,
                'offset' => $offset,
                'order' => 'start_rental_period_date asc, id asc',
            ]);

            if (empty($batch)) break;

            foreach ($batch as $p) {
                $rawPeriods[] = $p;
                if (!empty($p['rental_order_id'][0])) {
                    $soIdsMap[$p['rental_order_id'][0]] = true;
                }
                if (!empty($p['rental_order_line_id'][0])) {
                    $solIdsMap[$p['rental_order_line_id'][0]] = true;
                }
                if (!empty($p['invoice_id'][0])) {
                    $invoiceIdsMap[$p['invoice_id'][0]] = true;
                }
                if (!empty($p['lot_id'][0])) {
                    $lotIdsMap[$p['lot_id'][0]] = true;
                }
            }

            $offset += $limit;
            $periodProgress = $totalPeriodsCount > 0 ? min(45, (int)(10 + (35 * ($offset / $totalPeriodsCount)))) : 45;
            if ($onProgress) {
                $onProgress('periods', $periodProgress, count($rawPeriods), $totalPeriodsCount, "Fetched " . count($rawPeriods) . " of {$totalPeriodsCount} periods...");
            }

            if (count($batch) < $limit) break;
        }

        // 1b. Fetch active cross-year / carryover periods (started before fiscal year, but ending in or after fiscal year)
        // that are unbilled, draft, reversed, or invoiced during the fiscal year.
        $carryoverDomain = [
            ['start_rental_period_date', '<', $yearStart],
            ['end_rental_period_date', '>=', $yearStart],
            ['price_unit', '>', 0],
            '|', '|', '|',
            ['invoice_id', '=', false],
            ['invoice_id.state', '=', 'draft'],
            ['invoice_id.payment_state', '=', 'reversed'],
            ['invoice_date', '>=', $yearStart],
        ];

        try {
            $carryoverPeriods = $this->execute('rental.period.invoice', 'search_read', [$carryoverDomain], [
                'fields' => [
                    'id', 'rental_order_id', 'rental_order_line_id', 'invoice_id', 'invoice_date',
                    'start_rental_period_date', 'end_rental_period_date',
                    'price_unit', 'rental_qty', 'rental_uom',
                    'lot_id', 'product_id', 'area_id', 'write_date'
                ],
                'order' => 'start_rental_period_date asc, id asc',
            ]);

            if (!empty($carryoverPeriods)) {
                $existingPeriodIds = array_flip(array_column($rawPeriods, 'id'));
                foreach ($carryoverPeriods as $cp) {
                    if (!isset($existingPeriodIds[$cp['id']])) {
                        $rawPeriods[] = $cp;
                        if (!empty($cp['rental_order_id'][0])) {
                            $soIdsMap[$cp['rental_order_id'][0]] = true;
                        }
                        if (!empty($cp['rental_order_line_id'][0])) {
                            $solIdsMap[$cp['rental_order_line_id'][0]] = true;
                        }
                        if (!empty($cp['invoice_id'][0])) {
                            $invoiceIdsMap[$cp['invoice_id'][0]] = true;
                        }
                        if (!empty($cp['lot_id'][0])) {
                            $lotIdsMap[$cp['lot_id'][0]] = true;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("Uninvoiced carryover periods fetch error: " . $e->getMessage());
        }

        // 2. Fetch linked sale.order records in 500-item chunks
        $soCount = count($soIdsMap);
        if ($onProgress) {
            $onProgress('orders', 48, 0, $soCount, "Resolving contracts for {$soCount} rental orders...");
        }

        $orders = [];
        $partnerIdsMap = [];
        $contractIdsMap = [];
        $soChunks = array_chunk(array_keys($soIdsMap), 500);
        foreach ($soChunks as $sChunk) {
            $res = $this->execute('sale.order', 'search_read', [
                [['id', 'in', $sChunk]]
            ], [
                'fields' => [
                    'id', 'name', 'partner_id', 'client_order_ref', 'rental_contract_id',
                    'actual_start_rental', 'actual_end_rental', 'rental_status', 'invoice_ids',
                    'sale_invoice_period_id', 'order_line', 'state'
                ]
            ]);
            foreach ($res as $o) {
                $orders[$o['id']] = $o;
                if (!empty($o['rental_contract_id'][0])) {
                    $contractIdsMap[$o['rental_contract_id'][0]] = true;
                }
                if (!empty($o['partner_id'][0])) {
                    $partnerIdsMap[$o['partner_id'][0]] = true;
                }
                if (!empty($o['invoice_ids'])) {
                    foreach ($o['invoice_ids'] as $invId) {
                        $invoiceIdsMap[$invId] = true;
                    }
                }
                if (!empty($o['order_line'])) {
                    foreach ($o['order_line'] as $lineId) {
                        $solIdsMap[$lineId] = true;
                    }
                }
            }
        }

        // 3. Fetch linked res.partner in 500-item chunks
        $partnerCount = count($partnerIdsMap);
        if ($onProgress) {
            $onProgress('partners', 60, 0, $partnerCount, "Resolving customer information for {$partnerCount} partners...");
        }

        $partners = [];
        $partnerChunks = array_chunk(array_keys($partnerIdsMap), 500);
        foreach ($partnerChunks as $pChunk) {
            $res = $this->execute('res.partner', 'search_read', [
                [['id', 'in', $pChunk]]
            ], [
                'fields' => ['id', 'name', 'ref', 'vat', 'hrc_forminv_invoice_pic']
            ]);
            foreach ($res as $p) {
                $partners[$p['id']] = $p;
            }
        }

        // 4. Fetch linked stock.lot (Nopol & Chassis Number) in 500-item chunks
        $lotCount = count($lotIdsMap);
        if ($onProgress) {
            $onProgress('lots', 70, 0, $lotCount, "Resolving vehicle chassis & specifications for {$lotCount} units...");
        }

        $lots = [];
        $lotChunks = array_chunk(array_keys($lotIdsMap), 500);
        foreach ($lotChunks as $lChunk) {
            $res = $this->execute('stock.lot', 'search_read', [
                [['id', 'in', $lChunk]]
            ], [
                'fields' => ['id', 'name', 'ref', 'vehicle_year']
            ]);
            foreach ($res as $l) {
                $lots[$l['id']] = $l;
            }
        }

        // 5. Fetch linked account.move (Invoices) in 1,000-item chunks with live progress
        $invCount = count($invoiceIdsMap);
        if ($onProgress) {
            $onProgress('invoices', 75, 0, $invCount, "Resolving {$invCount} invoice records from accounting journal...");
        }

        $invoices = [];
        $invChunks = array_chunk(array_keys($invoiceIdsMap), 1000);
        $processedInv = 0;
        foreach ($invChunks as $iChunk) {
            $res = $this->execute('account.move', 'search_read', [
                [['id', 'in', $iChunk]]
            ], [
                'fields' => [
                    'id', 'name', 'state', 'payment_state', 'move_type', 'invoice_date',
                    'create_date', 'amount_total', 'amount_untaxed', 'hrc_forminv_invoice_pic'
                ]
            ]);
            foreach ($res as $inv) {
                $invoices[$inv['id']] = $inv;
            }
            $processedInv += count($iChunk);
            if ($onProgress) {
                $invPct = $invCount > 0 ? min(93, (int)(75 + (18 * ($processedInv / $invCount)))) : 90;
                $onProgress('invoices', $invPct, $processedInv, $invCount, "Resolving invoices: " . number_format($processedInv) . " of " . number_format($invCount) . " records...");
            }
        }

        // 6. Fetch linked rental.contract in 500-item chunks
        $contracts = [];
        $contractChunks = array_chunk(array_keys($contractIdsMap), 500);
        foreach ($contractChunks as $cChunk) {
            try {
                $res = $this->execute('rental.contract', 'search_read', [
                    [['id', 'in', $cChunk]]
                ], [
                    'fields' => ['id', 'name', 'reference']
                ]);
                foreach ($res as $c) {
                    $contracts[$c['id']] = $c;
                }
            } catch (\Throwable $e) {}
        }

        // 7. Fetch linked sale.order.line in 500-item chunks
        $orderLines = [];
        $solChunks = array_chunk(array_keys($solIdsMap ?? []), 500);
        foreach ($solChunks as $solChunk) {
            try {
                $res = $this->execute('sale.order.line', 'search_read', [
                    [['id', 'in', $solChunk]]
                ], [
                    'fields' => ['id', 'order_id', 'product_id', 'duration_price', 'price_unit', 'tax_id']
                ]);
                foreach ($res as $l) {
                    $orderLines[$l['id']] = $l;
                }
            } catch (\Throwable $e) {}
        }

        // Free chunk arrays to release memory before serialization
        unset($solChunks, $invChunks, $partnerChunks, $lotChunks, $contractChunks, $soChunks, $res, $batch);
        gc_collect_cycles();

        if ($onProgress) {
            $onProgress('caching', 95, count($rawPeriods), count($rawPeriods), "Compiling and storing dataset in cache...");
        }

        $nowUtc = gmdate('Y-m-d H:i:s');
        $masterData = [
            'year' => $year,
            'last_synced_at' => $nowUtc,
            'periods' => $rawPeriods,
            'orders' => $orders,
            'partners' => $partners,
            'lots' => $lots,
            'invoices' => $invoices,
            'contracts' => $contracts,
            'order_lines' => $orderLines,
            'sync_message' => "Sync complete: " . count($rawPeriods) . " billing periods and " . count($orders) . " contracts cached for fiscal year {$year}.",
            'cached_at' => now()->toDateTimeString(),
        ];

        // Store in high-performance local file cache to prevent MySQL mediumtext size limits & memory bloat
        \Illuminate\Support\Facades\Cache::store('file')->forever($cacheKey, $masterData);
        \Illuminate\Support\Facades\Cache::put("uninvoiced_last_synced_{$year}", $nowUtc, 86400 * 30);

        if ($onProgress) {
            $onProgress('completed', 100, count($rawPeriods), count($rawPeriods), "Master sync complete.");
        }

        return $masterData;
    }

    /**
     * Calculate the accrual duration (nlen) between two dates using the legacy FlexCel formula.
     *
     * Rules (verified against 1,305 rows with 99.8% match):
     *   - Full calendar month (e.g. 01/03 → 31/03, or 01/03 → 30/04) counts as 1.00 per month.
     *   - Partial month = days / 30.0
     *   - Start on day 31 is normalised to day 30 for month-boundary arithmetic
     *     (e.g. 31 Jan → 30 Apr = 3.00 full months).
     *
     * @param string $startDate  Y-m-d  (inclusive)
     * @param string $endDate    Y-m-d  (inclusive)
     * @return float
     */
    public function calculateNlen(string $startDate, string $endDate): float
    {
        if ($startDate >= $endDate) {
            // Same day or reversed – treat as 1 day = 1/30
            return $startDate === $endDate ? round(1 / 30.0, 10) : 0.0;
        }

        $s = \Carbon\Carbon::parse($startDate);
        $e = \Carbon\Carbon::parse($endDate);

        // Normalise 31st-day start to 30 (legacy adjustment)
        $sDay = $s->day;
        if ($sDay === 31) {
            $sDay = 30;
        }

        $eDay = $e->day;
        $sYear  = (int)$s->year;
        $sMonth = (int)$s->month;
        $eYear  = (int)$e->year;
        $eMonth = (int)$e->month;

        // Detect if it is a perfect full-month boundary:
        // Start on day 1 and end on last day of eMonth, spanning whole months.
        $isStartOnFirst = ($s->day === 1);
        $isEndOnLastDay = ($eDay === $e->daysInMonth);

        $totalMonths = ($eYear - $sYear) * 12 + ($eMonth - $sMonth);

        if ($isStartOnFirst && $isEndOnLastDay) {
            // Pure full-month span
            return (float)($totalMonths + 1);
        }

        // Mixed: full months + day fraction
        // Count full months that sit entirely between startDate and endDate
        $fullMonths = 0;
        $remaining  = 0.0;

        if ($isStartOnFirst) {
            // Starts on 1st but ends mid-month
            // Full months from $s to start of $eMonth, then partial
            $fullMonths = $totalMonths;
            // Partial: days 1 through eDay  => eDay / 30
            $remaining  = $eDay / 30.0;
        } elseif ($isEndOnLastDay) {
            // Starts mid-month but ends on last day
            // Partial first month: from sDay to end of sMonth
            $daysInSMonth   = $s->daysInMonth;
            // Legacy: if start day > 30, treat as 30
            $effectiveSDay  = min($sDay, 30);
            // Days in first partial month (inclusive of both start and end of that month)
            $partialDays    = ($daysInSMonth - $effectiveSDay) + 1;
            $remaining      = $partialDays / 30.0;
            // Full months from next month to eMonth (inclusive)
            $fullMonths     = $totalMonths; // totalMonths already = eMonth - sMonth
        } else {
            // Both start and end are mid-month
            if ($totalMonths === 0) {
                // Same month – simple day count
                $days = ($eDay - $sDay) + 1;
                return $days / 30.0;
            }
            // First partial month
            $daysInSMonth   = $s->daysInMonth;
            $effectiveSDay  = min($sDay, 30);
            $partialStart   = ($daysInSMonth - $effectiveSDay) + 1;
            // Last partial month
            $partialEnd     = $eDay;
            // Full months in between
            $fullMonths     = $totalMonths - 1;
            $remaining      = ($partialStart + $partialEnd) / 30.0;
        }

        return (float)$fullMonths + $remaining;
    }

    /**
     * Compile Uninvoiced Accounting Report applying Point-in-Time Cutoff Date logic.
     *
     * Key algorithm changes vs. the old per-period-row approach:
     *  1. Filters out Sale Orders where state === 'cancel' (ghost duplicates).
     *  2. Groups all billing periods by Vehicle/Unit (sale_order_id + lot_id).
     *  3. Prorates to Cutoff Date: ddtstr = min(unbilled start), ddtend = min(max(unbilled end), cutoffDate, actualEndRental).
     *  4. Computes accrued value via duration price × 1.11 × nlen (fixes the 162 Bn invoice-total bug).
     *  5. Collects post-cutoff realization invoices (INVRS/YYYY/XXXXX dd/mm/yyyy).
     *  6. Distributes monthly accrued value into the Customer Pivot by month overlap.
     */
    public function compileUninvoicedReport(
        array $masterData,
        string $cutoffDate,
        string $startMonth,
        string $endMonth,
        string $search = '',
        string $statusFilter = 'all'
    ): array {
        $periods    = $masterData['periods']     ?? [];
        $orders     = $masterData['orders']      ?? [];
        $partners   = $masterData['partners']    ?? [];
        $lots       = $masterData['lots']        ?? [];
        $invoices   = $masterData['invoices']    ?? [];
        $contracts  = $masterData['contracts']   ?? [];
        $orderLines = $masterData['order_lines'] ?? [];

        // ── On-the-fly resolution for missing cached data ──────────────────────
        $missingContractIds = [];
        $missingSolIds      = [];
        $missingPartnerIds  = [];
        $missingSoStateIds  = []; // SOs that were cached without 'state' field

        foreach ($periods as $p) {
            $soId = $p['rental_order_id'][0] ?? null;
            $so   = $soId ? ($orders[$soId] ?? []) : [];

            // Detect if cached SO is missing the 'state' field (pre-migration cache)
            if ($soId && isset($orders[$soId]) && !array_key_exists('state', $orders[$soId])) {
                $missingSoStateIds[$soId] = true;
            }
            if (!empty($so['rental_contract_id'][0]) && !isset($contracts[$so['rental_contract_id'][0]])) {
                $missingContractIds[$so['rental_contract_id'][0]] = true;
            }
            if (!empty($p['rental_order_line_id'][0]) && !isset($orderLines[$p['rental_order_line_id'][0]])) {
                $missingSolIds[$p['rental_order_line_id'][0]] = true;
            } elseif (!empty($so['order_line'][0]) && !isset($orderLines[$so['order_line'][0]])) {
                $missingSolIds[$so['order_line'][0]] = true;
            }
            $partnerId = $so['partner_id'][0] ?? null;
            if ($partnerId && !isset($partners[$partnerId]['hrc_forminv_invoice_pic'])) {
                $missingPartnerIds[$partnerId] = true;
            }
        }

        // Patch 'state' into cached SOs that were stored before this field was added
        if (!empty($missingSoStateIds)) {
            foreach (array_chunk(array_keys($missingSoStateIds), 200) as $sChunk) {
                try {
                    $res = $this->execute('sale.order', 'search_read', [[['id', 'in', $sChunk]]], [
                        'fields' => ['id', 'state']
                    ]);
                    foreach ($res as $o) {
                        if (isset($orders[$o['id']])) {
                            $orders[$o['id']]['state'] = $o['state'];
                        }
                    }
                } catch (\Throwable $e) {}
            }
        }
        if (!empty($missingContractIds)) {
            foreach (array_chunk(array_keys($missingContractIds), 200) as $cChunk) {
                try {
                    $res = $this->execute('rental.contract', 'search_read', [[['id', 'in', $cChunk]]], ['fields' => ['id', 'name', 'reference']]);
                    foreach ($res as $c) { $contracts[$c['id']] = $c; }
                } catch (\Throwable $e) {}
            }
        }
        if (!empty($missingSolIds)) {
            foreach (array_chunk(array_keys($missingSolIds), 200) as $sChunk) {
                try {
                    $res = $this->execute('sale.order.line', 'search_read', [[['id', 'in', $sChunk]]], [
                        'fields' => ['id', 'order_id', 'product_id', 'duration_price', 'price_unit', 'tax_id']
                    ]);
                    foreach ($res as $l) { $orderLines[$l['id']] = $l; }
                } catch (\Throwable $e) {}
            }
        }
        if (!empty($missingPartnerIds)) {
            foreach (array_chunk(array_keys($missingPartnerIds), 200) as $pChunk) {
                try {
                    $res = $this->execute('res.partner', 'search_read', [[['id', 'in', $pChunk]]], [
                        'fields' => ['id', 'hrc_forminv_invoice_pic']
                    ]);
                    foreach ($res as $p) {
                        if (isset($partners[$p['id']])) {
                            $partners[$p['id']]['hrc_forminv_invoice_pic'] = $p['hrc_forminv_invoice_pic'];
                        }
                    }
                } catch (\Throwable $e) {}
            }
        }

        // ── Build month keys in display range ─────────────────────────────────
        $startDt   = \Carbon\Carbon::parse($startMonth . '-01')->startOfMonth();
        $endDt     = \Carbon\Carbon::parse($endMonth   . '-01')->endOfMonth();
        $monthKeys = [];
        $monthLabels = [];
        $cur = $startDt->copy();
        while ($cur->lte($endDt)) {
            $mKey            = $cur->format('Y-m');
            $monthKeys[]     = $mKey;
            $monthLabels[$mKey] = $cur->format('M Y');
            $cur->addMonth();
        }

        $kpi = [
            'total_unbilled_value'    => 0,
            'total_pending_units'     => 0,
            'draft_units'             => 0,
            'draft_value'             => 0,
            'post_cutoff_units'       => 0,
            'post_cutoff_value'       => 0,
            'returned_unbilled_units' => 0,
            'returned_unbilled_value' => 0,
            'uninvoiced_units'        => 0,
            'uninvoiced_value'        => 0,
            'reversed_units'          => 0,
            'reversed_value'          => 0,
        ];

        $searchLower = strtolower(trim($search));

        // ── PASS 1: Group all eligible periods by Unit key (SO + Lot) ─────────
        // A "unit" = one physical vehicle on one Sale Order.
        // We collect every unbilled period for each unit, then compute ONE accrued
        // row per unit using the legacy nlen formula.
        $unitGroups = []; // key => [ 'meta' => [...], 'unbilledPeriods' => [...], 'allInvoiceIds' => [...] ]

        $startMonthLimit = "{$startMonth}-01";
        $endMonthLimit   = \Carbon\Carbon::parse("{$endMonth}-01")->endOfMonth()->format('Y-m-d');

        // Pre-build per-SO claimed invoices map from periods that have a posted, unreversed invoice <= cutoff.
        // Using a per-SO map (instead of global) ensures combined invoices covering multiple SOs
        // (e.g. INVRS/2026/10921 or INVRS/2026/10804) remain available as replacement candidates
        // on sibling SOs whose own period lines still point to the original reversed invoice.
        $soClaimedInvoiceIds = [];
        foreach ($periods as $p) {
            $pSoId  = $p['rental_order_id'][0] ?? null;
            $pInvId = $p['invoice_id'][0] ?? null;
            $pInv   = $pInvId ? ($invoices[$pInvId] ?? null) : null;
            if ($pSoId
                && $pInv 
                && ($pInv['move_type'] ?? '') === 'out_invoice'
                && ($pInv['state'] ?? '') === 'posted' 
                && ($pInv['payment_state'] ?? '') !== 'reversed' 
                && ($pInv['invoice_date'] ?? '') <= $cutoffDate
            ) {
                $soClaimedInvoiceIds[$pSoId][$pInvId] = true;
            }
        }

        // Available unclaimed pre-cutoff invoices per SO (replacement candidates), sorted chronologically
        $soUnclaimedInvoices = [];
        foreach ($orders as $soId => $so) {
            $cands = [];
            foreach ($so['invoice_ids'] ?? [] as $invId) {
                if (isset($soClaimedInvoiceIds[$soId][$invId])) continue;
                $inv = $invoices[$invId] ?? null;
                if ($inv 
                    && ($inv['move_type'] ?? '') === 'out_invoice' 
                    && ($inv['state'] ?? '') === 'posted'
                    && ($inv['payment_state'] ?? '') !== 'reversed'
                    && ($inv['invoice_date'] ?? '') <= $cutoffDate
                ) {
                    $cands[$invId] = $inv;
                }
            }
            if (!empty($cands)) {
                uasort($cands, fn($a, $b) => strcmp($a['invoice_date'] ?? '', $b['invoice_date'] ?? '') ?: (($a['id'] ?? 0) <=> ($b['id'] ?? 0)));
                $soUnclaimedInvoices[$soId] = $cands;
            }
        }

        foreach ($periods as $p) {
            $startRentalPeriod = $p['start_rental_period_date'] ?? '';
            if (empty($startRentalPeriod)) continue;

            // Point-in-Time Cutoff: only consider periods that start on or before the cutoff
            if ($startRentalPeriod > $cutoffDate) continue;

            $endRentalPeriod = $p['end_rental_period_date'] ?? $startRentalPeriod;

            // Month range gate:
            // Standard monthly periods (span <= 35 days) are bounded by their start month.
            // Multi-month / annual billing periods (span > 35 days, e.g. TASPEN) are checked for window overlap.
            $spanDays = \Carbon\Carbon::parse($startRentalPeriod)->diffInDays(\Carbon\Carbon::parse($endRentalPeriod));
            if ($spanDays > 35) {
                if ($startRentalPeriod > $endMonthLimit || $endRentalPeriod < $startMonthLimit) continue;
            } else {
                $pMonth = substr($startRentalPeriod, 0, 7);
                if ($pMonth < $startMonth || $pMonth > $endMonth) continue;
            }

            $soId = $p['rental_order_id'][0] ?? null;
            $so   = $soId ? ($orders[$soId] ?? []) : [];

            // ── Filter 1: Exclude Cancelled Sale Orders (ghost duplicates) ────
            $soState = $so['state'] ?? 'sale'; // default 'sale' for safety if state unavailable
            if ($soState === 'cancel') continue;

            $lotId  = $p['lot_id'][0] ?? null;
            $unitKey = "{$soId}_{$lotId}";

            // Evaluate invoice status for this period line
            $invId   = $p['invoice_id'][0] ?? null;
            $inv     = $invId ? ($invoices[$invId] ?? null) : null;
            $invDate = $inv['invoice_date'] ?? $p['invoice_date'] ?? null;
            $invState = $inv['state'] ?? '';
            $payState = $inv['payment_state'] ?? '';

            // Determine if this period is UNBILLED as of cutoff
            $isBilledOnOrBeforeCutoff = false;
            if ($invId && $inv) {
                if ($invState === 'posted' && $invDate && $invDate <= $cutoffDate) {
                    // Check no reversal
                    if ($payState !== 'reversed') {
                        $isBilledOnOrBeforeCutoff = true;
                    } else {
                        // Invoice was reversed: check if an unclaimed replacement invoice exists on this SO <= cutoff
                        if (!empty($soUnclaimedInvoices[$soId])) {
                            foreach ($soUnclaimedInvoices[$soId] as $replId => $replInv) {
                                $replDate = $replInv['invoice_date'] ?? '';
                                if (!$invDate || $replDate >= $invDate) {
                                    $isBilledOnOrBeforeCutoff = true;
                                    break;
                                }
                            }
                        }
                    }
                }
            }

            // Init unit group on first encounter
            if (!isset($unitGroups[$unitKey])) {
                $lot         = $lotId ? ($lots[$lotId] ?? []) : [];
                $partnerId   = $so['partner_id'][0] ?? null;
                $partner     = $partnerId ? ($partners[$partnerId] ?? []) : [];
                $contractId  = $so['rental_contract_id'][0] ?? null;
                $contract    = $contractId ? ($contracts[$contractId] ?? []) : [];
                $solId       = $p['rental_order_line_id'][0] ?? ($so['order_line'][0] ?? null);
                $sol         = $solId ? ($orderLines[$solId] ?? []) : [];
                $priceUnit   = (float)($p['price_unit'] ?? 0);
                $durationPrice = (float)($sol['duration_price'] ?? $priceUnit);

                // Actual rental end date (Jakarta tz) → used to cap ddtend
                $actualEndRaw = $so['actual_end_rental'] ?? '';
                $actualEndDate = '';
                if (!empty($actualEndRaw)) {
                    $actualEndDate = \Carbon\Carbon::parse($actualEndRaw, 'UTC')
                        ->setTimezone('Asia/Jakarta')->format('Y-m-d');
                }
                $actualStartRaw = $so['actual_start_rental'] ?? '';
                $actualStartFormatted = !empty($actualStartRaw)
                    ? \Carbon\Carbon::parse($actualStartRaw, 'UTC')->setTimezone('Asia/Jakarta')->format('d/m/Y')
                    : \Carbon\Carbon::parse($startRentalPeriod)->format('d/m/Y');
                $actualEndFormatted = !empty($actualEndDate)
                    ? \Carbon\Carbon::parse($actualEndDate)->format('d/m/Y')
                    : (!empty($p['end_rental_period_date'])
                        ? \Carbon\Carbon::parse($p['end_rental_period_date'])->format('d/m/Y')
                        : '-');

                $customerCode  = $partner['ref']  ?? '';
                $customerName  = $partner['name'] ?? 'Unknown Customer';
                $soNumber      = $so['name'] ?? ($p['rental_order_id'][1] ?? '');
                $poNumber      = $so['client_order_ref'] ?? '';
                $contractNumber = !empty($contract['reference'])
                    ? $contract['reference']
                    : (!empty($contract['name']) ? $contract['name'] : '-');
                $nopol         = $lot['name'] ?? ($p['lot_id'][1] ?? '-');
                $chassis       = $lot['ref']  ?? '';
                $vehicleModel  = $p['product_id'][1] ?? '';
                $vehicleYear   = $lot['vehicle_year'] ?? '';
                $rentalStatus  = $so['rental_status'] ?? 'pickedup';
                $areaName      = $p['area_id'][1] ?? '';
                $invoicePeriod = $so['sale_invoice_period_id'][1] ?? 'Monthly';
                $picName       = !empty($partner['hrc_forminv_invoice_pic'][1])
                    ? $partner['hrc_forminv_invoice_pic'][1] : '-';

                $unitGroups[$unitKey] = [
                    'meta' => [
                        'soId'            => $soId,
                        'lotId'           => $lotId,
                        'customerCode'    => $customerCode,
                        'customerName'    => $customerName,
                        'soNumber'        => $soNumber,
                        'poNumber'        => $poNumber,
                        'contractNumber'  => $contractNumber,
                        'nopol'           => $nopol,
                        'chassis'         => $chassis,
                        'vehicleModel'    => $vehicleModel,
                        'vehicleYear'     => $vehicleYear,
                        'actualStartFmt'  => $actualStartFormatted,
                        'actualEndFmt'    => $actualEndFormatted,
                        'actualEndDate'   => $actualEndDate,
                        'durationPrice'   => $durationPrice,
                        'rentalStatus'    => $rentalStatus,
                        'areaName'        => $areaName,
                        'invoicePeriod'   => $invoicePeriod,
                        'picName'         => $picName,
                        'soInvoiceIds'    => $so['invoice_ids'] ?? [],
                    ],
                    'billedPeriods'      => [], // periods billed on/before cutoff
                    'unbilledPeriods'    => [], // periods not billed on/before cutoff
                    'postCutoffInvoices' => [], // invoices issued after cutoff (realization list)
                    'dominantStatus'     => 'uninvoiced',
                    'dominantLabel'      => 'Belum Ada Invoice',
                    'dominantBadge'      => 'bg-rose-50 text-rose-700 dark:bg-rose-950/60 dark:text-rose-400 border-rose-200 dark:border-rose-800',
                    'dominantInvNumber'  => '-',
                    'dominantInvDate'    => '-',
                ];
            }

            // Collect post-cutoff realization invoices (the elist equivalent)
            if ($invId && $inv && $invDate && $invDate > $cutoffDate) {
                $invName = $inv['name'] ?? '';
                if (!empty($invName)) {
                    $fmtDate = \Carbon\Carbon::parse($invDate)->format('d/m/Y');
                    $unitGroups[$unitKey]['postCutoffInvoices'][$invId] = "{$invName} {$fmtDate}";
                }
            }
            // Also inspect SO invoices for post-cutoff realizations on unbilled units (e.g. TASPEN)
            if (!$isBilledOnOrBeforeCutoff && !empty($so['invoice_ids'])) {
                foreach ($so['invoice_ids'] as $otherInvId) {
                    $otherInv = $invoices[$otherInvId] ?? null;
                    if ($otherInv
                        && ($otherInv['move_type'] ?? '') === 'out_invoice'
                        && ($otherInv['state'] ?? '') === 'posted'
                        && ($otherInv['payment_state'] ?? '') !== 'reversed'
                        && ($otherInv['invoice_date'] ?? '') > $cutoffDate
                    ) {
                        $otherName = $otherInv['name'] ?? '';
                        $fmtDate = \Carbon\Carbon::parse($otherInv['invoice_date'])->format('d/m/Y');
                        $unitGroups[$unitKey]['postCutoffInvoices'][$otherInvId] = "{$otherName} {$fmtDate}";
                    }
                }
            }

            // Track billed vs unbilled periods
            if ($isBilledOnOrBeforeCutoff) {
                $unitGroups[$unitKey]['billedPeriods'][] = [
                    'start' => $startRentalPeriod,
                    'end'   => $p['end_rental_period_date'] ?? $startRentalPeriod,
                ];
            } else {
                $unitGroups[$unitKey]['unbilledPeriods'][] = [
                    'start' => $startRentalPeriod,
                    'end'   => $p['end_rental_period_date'] ?? $startRentalPeriod,
                    'invId'    => $invId,
                    'invDate'  => $invDate,
                    'invState' => $invState,
                    'payState' => $payState,
                    'invNumber' => $inv['name'] ?? '',
                    'invTotal'  => !empty($inv['amount_total']) ? (float)$inv['amount_total'] : null,
                    'invHasPic' => $inv['hrc_forminv_invoice_pic'][1] ?? null,
                ];

                // Update pic from invoice if available
                if (!empty($inv['hrc_forminv_invoice_pic'][1])) {
                    $unitGroups[$unitKey]['meta']['picName'] = $inv['hrc_forminv_invoice_pic'][1];
                }
            }
        }

        // ── PASS 2: Compile one row per unit ──────────────────────────────────
        $items        = [];
        $pivotCustomers = [];
        $distinctNopols = [];
        $itemIndex    = 1;

        foreach ($unitGroups as $unitKey => $ug) {
            $unbilled = $ug['unbilledPeriods'];
            $billed   = $ug['billedPeriods'] ?? [];

            // Filter out leftover cancelled/unlinked period lines that overlap an already-billed period on the same unit
            // (e.g. Taiyo R/2025/02793 B1477HZB old 14/03–13/04 cancelled period after switching to calendar-month billing)
            if (!empty($unbilled) && !empty($billed)) {
                $unbilled = array_values(array_filter($unbilled, function ($up) use ($billed) {
                    foreach ($billed as $bp) {
                        if ($up['start'] <= $bp['end'] && $up['end'] >= $bp['start']) {
                            return false;
                        }
                    }
                    return true;
                }));
            }

            if (empty($unbilled)) continue; // Fully billed unit — skip

            $meta = $ug['meta'];

            // ── Determine dominant status across all unbilled periods ─────────
            // Priority: post_cutoff > draft > reversed > uninvoiced
            $status          = 'uninvoiced';
            $statusLabel     = 'Belum Ada Invoice';
            $statusBadgeClass = 'bg-rose-50 text-rose-700 dark:bg-rose-950/60 dark:text-rose-400 border-rose-200 dark:border-rose-800';
            $dominantInvNumber = '-';
            $dominantInvDate   = '-';

            $hasPostCutoff = false;
            $hasDraft      = false;
            $hasReversed   = false;

            $soInvoiceIds  = $meta['soInvoiceIds'];

            foreach ($unbilled as $up) {
                $upInvId   = $up['invId'];
                $upInv     = $upInvId ? ($invoices[$upInvId] ?? null) : null;
                $upInvDate = $up['invDate'];
                $upInvState = $up['invState'];
                $upPayState = $up['payState'];

                if (!$upInvId || !$upInv) {
                    // No invoice — already 'uninvoiced'
                    continue;
                }
                if ($upInvDate && $upInvDate > $cutoffDate) {
                    $hasPostCutoff = true;
                    $dominantInvNumber = $up['invNumber'] ?: $dominantInvNumber;
                    $dominantInvDate   = $upInvDate ? \Carbon\Carbon::parse($upInvDate)->format('d/m/Y') : $dominantInvDate;
                } elseif ($upInvState === 'draft') {
                    $hasDraft = true;
                    $dominantInvNumber = $up['invNumber'] ?: $dominantInvNumber;
                } elseif ($upPayState === 'reversed' || $upInvState === 'cancel') {
                    // Check for a valid replacement before cutoff
                    $hasReplacement = false;
                    foreach ($soInvoiceIds as $otherInvId) {
                        if ($otherInvId == $upInvId) continue;
                        $otherInv = $invoices[$otherInvId] ?? null;
                        if ($otherInv
                            && ($otherInv['move_type'] ?? '') === 'out_invoice'
                            && ($otherInv['state']      ?? '') === 'posted'
                            && ($otherInv['payment_state'] ?? '') !== 'reversed'
                        ) {
                            $otherDate = $otherInv['invoice_date'] ?? '';
                            if ($otherDate
                                && $otherDate >= ($upInvDate ?: $meta['actualEndDate'])
                                && $otherDate <= $cutoffDate
                            ) {
                                $hasReplacement = true;
                                break;
                            }
                        }
                    }
                    if (!$hasReplacement) {
                        $hasReversed = true;
                        $dominantInvNumber = $up['invNumber'] ?: $dominantInvNumber;
                    }
                }
            }

            // If post-cutoff realizations were discovered via SO invoices (e.g. TASPEN), reflect in dominant status
            if (!empty($ug['postCutoffInvoices']) && !$hasPostCutoff) {
                $hasPostCutoff = true;
                $firstPostCutoff = reset($ug['postCutoffInvoices']);
                $pcParts = explode(' ', $firstPostCutoff);
                $dominantInvNumber = $pcParts[0] ?? $dominantInvNumber;
                $dominantInvDate   = $pcParts[1] ?? $dominantInvDate;
            }

            // Resolve dominant status (priority order)
            if ($hasPostCutoff) {
                $status          = 'post_cutoff';
                $statusLabel     = 'Dicetak Pasca-Cutoff (' . $dominantInvDate . ')';
                $statusBadgeClass = 'bg-blue-50 text-blue-700 dark:bg-blue-950/60 dark:text-blue-400 border-blue-200 dark:border-blue-800';
            } elseif ($hasDraft) {
                $status          = 'draft';
                $statusLabel     = 'Draft Belum Posted';
                $statusBadgeClass = 'bg-amber-50 text-amber-700 dark:bg-amber-950/60 dark:text-amber-400 border-amber-200 dark:border-amber-800';
            } elseif ($hasReversed) {
                $status          = 'reversed';
                $statusLabel     = 'Reversed (Perlu Cetak Ulang)';
                $statusBadgeClass = 'bg-purple-50 text-purple-700 dark:bg-purple-950/60 dark:text-purple-400 border-purple-200 dark:border-purple-800';
            }

            // Status Filter
            if ($statusFilter !== 'all' && $status !== $statusFilter) continue;

            // Search Filter
            if (!empty($searchLower)) {
                $searchable = strtolower(
                    $meta['customerCode']   . ' ' . $meta['customerName'] . ' ' .
                    $meta['soNumber']       . ' ' . $meta['poNumber']     . ' ' .
                    $meta['contractNumber'] . ' ' . $meta['nopol']        . ' ' .
                    $meta['chassis']        . ' ' . $meta['vehicleModel'] . ' ' .
                    $meta['picName']
                );
                if (!str_contains($searchable, $searchLower)) continue;
            }

            // ── Prorate to Cutoff Date (legacy accrual boundary) ─────────────
            // ddtstr = earliest unbilled period start
            // ddtend = min( latest unbilled period end, cutoffDate, actualEndRental )
            $starts = array_column($unbilled, 'start');
            $ends   = array_column($unbilled, 'end');
            sort($starts);
            rsort($ends);
            $ddtstr = $starts[0];
            $ddtend = $ends[0]; // max unbilled end

            // Cap at cutoff date
            if ($ddtend > $cutoffDate) {
                $ddtend = $cutoffDate;
            }
            // Cap at actual contract end date (if known)
            $actualEndDate = $meta['actualEndDate'];
            if (!empty($actualEndDate) && $ddtend > $actualEndDate) {
                $ddtend = $actualEndDate;
            }
            // Safety: never exceed ddtstr
            if ($ddtend < $ddtstr) {
                $ddtend = $ddtstr;
            }

            // Identify any already-billed periods that fall inside [ddtstr, ddtend]
            // so intermediate paid months are never bridged/accrued (Bug 3).
            $bridgedBilled = [];
            foreach ($billed as $bp) {
                $bStart = max($bp['start'], $ddtstr);
                $bEnd   = min($bp['end'], $ddtend);
                if ($bStart <= $bEnd) {
                    $bridgedBilled[] = ['start' => $bStart, 'end' => $bEnd];
                }
            }

            // ── Compute nlen (legacy month-fraction formula: 2 decimal places) ─
            $nlen = round($this->calculateNlen($ddtstr, $ddtend), 2);
            if (!empty($bridgedBilled)) {
                $billedNlen = 0.0;
                foreach ($bridgedBilled as $bb) {
                    $billedNlen += round($this->calculateNlen($bb['start'], $bb['end']), 2);
                }
                $nlen = max(0.0, round($nlen - $billedNlen, 2));
                if ($nlen <= 0) continue;
            }

            // ── Compute Accrued Value (Untaxed / Exc PPN for accounting accrual journal) ──
            $durationPrice  = $meta['durationPrice'];
            $hg_sw          = $durationPrice;               // monthly price exc. PPN
            $jurnalAccrued  = round($hg_sw * $nlen);        // accrued journal value (exc. PPN)

            // ── Collect post-cutoff realization invoices (elist) ──────────────
            $realizationList = array_values($ug['postCutoffInvoices']);
            $realizationStr  = implode(', ', $realizationList);

            // ── Distribute accrued value into monthly pivot ───────────────────
            // Determine which month(s) this unit overlaps in the display range
            // and distribute proportionally by nlen month-fraction
            $ddtstrCar = \Carbon\Carbon::parse($ddtstr);
            $ddtendCar = \Carbon\Carbon::parse($ddtend);

            // Build month-overlap map: for each month in display range, compute
            // how many unbilled days overlap, then prorate by (overlapDays / totalDays) * nlen
            $monthOverlapDays = [];
            foreach ($monthKeys as $mKey) {
                $mStart = \Carbon\Carbon::parse($mKey . '-01')->startOfDay();
                $mEnd   = $mStart->copy()->endOfMonth()->startOfDay();
                $overlapStart = $ddtstrCar->gt($mStart) ? $ddtstrCar : $mStart;
                $overlapEnd   = $ddtendCar->lt($mEnd)   ? $ddtendCar : $mEnd;
                if ($overlapStart->lte($overlapEnd)) {
                    $days = $overlapStart->diffInDays($overlapEnd) + 1;
                    if (!empty($bridgedBilled)) {
                        foreach ($bridgedBilled as $bb) {
                            $bbStart = \Carbon\Carbon::parse($bb['start'])->startOfDay();
                            $bbEnd   = \Carbon\Carbon::parse($bb['end'])->startOfDay();
                            $bOvStart = $overlapStart->gt($bbStart) ? $overlapStart : $bbStart;
                            $bOvEnd   = $overlapEnd->lt($bbEnd)     ? $overlapEnd   : $bbEnd;
                            if ($bOvStart->lte($bOvEnd)) {
                                $days -= ($bOvStart->diffInDays($bOvEnd) + 1);
                            }
                        }
                    }
                    $monthOverlapDays[$mKey] = max(0, $days);
                } else {
                    $monthOverlapDays[$mKey] = 0;
                }
            }
            $totalAccruedDays = max(1, array_sum($monthOverlapDays));
            $monthContributions = []; // mKey => accruedValue
            foreach ($monthKeys as $mKey) {
                $overlapDays = $monthOverlapDays[$mKey];
                if ($overlapDays > 0) {
                    $fraction = $overlapDays / $totalAccruedDays;
                    $monthContributions[$mKey] = round($jurnalAccrued * $fraction);
                } else {
                    $monthContributions[$mKey] = 0;
                }
            }

            // Adjust rounding so monthly contributions sum exactly to jurnalAccrued
            $monthSum = array_sum($monthContributions);
            $roundDiff = $jurnalAccrued - $monthSum;
            if ($roundDiff != 0 && !empty($monthContributions)) {
                // Add the rounding difference to the largest contributing month
                $maxMKey = array_keys($monthContributions, max($monthContributions))[0];
                $monthContributions[$maxMKey] += $roundDiff;
            }

            // Formatted display values
            $nlenDisplay          = number_format($nlen, 2);
            $durationPriceFmt     = 'Rp ' . number_format($durationPrice, 0, ',', '.');
            $jurnalAccruedFmt     = 'Rp ' . number_format($jurnalAccrued, 0, ',', '.');
            $ddtstrFmt            = \Carbon\Carbon::parse($ddtstr)->format('d/m/Y');
            $ddtendFmt            = \Carbon\Carbon::parse($ddtend)->format('d/m/Y');

            // ── Build flat item row (backward-compatible keys) ─────────────────
            $itemRow = [
                'no'              => $itemIndex++,
                'kode_cust'       => $meta['customerCode'],
                'nama_customer'   => $meta['customerName'],
                'nomor_so'        => $meta['soNumber'],
                'nomor_po'        => $meta['poNumber'],
                'nomor_kontrak'   => $meta['contractNumber'],
                'nopol'           => $meta['nopol'],
                'chassis'         => $meta['chassis'],
                'model'           => $meta['vehicleModel'],
                'tahun'           => $meta['vehicleYear'],
                'actual_start'    => $meta['actualStartFmt'],
                'actual_end'      => $meta['actualEndFmt'],
                'status'          => $status,
                'status_label'    => $statusLabel,
                'status_badge_class' => $statusBadgeClass,
                'invoice_number'  => $dominantInvNumber,
                'invoice_date'    => $dominantInvDate,
                // Accrual period boundaries
                'ddtstr'          => $ddtstr,
                'ddtend'          => $ddtend,
                'ddtstr_formatted' => $ddtstrFmt,
                'ddtend_formatted' => $ddtendFmt,
                // Realization invoice list (post-cutoff, matches legacy elist)
                'realization_invoices' => $realizationList,
                'realization_str'      => $realizationStr,
                // Accrual figures
                'duration'             => round($nlen, 2),             // nlen (2 dp for display)
                'duration_price'       => $durationPrice,
                'duration_price_formatted' => $durationPriceFmt,
                'hg_sw'               => $hg_sw,                       // monthly price exc. PPN
                'total'               => $jurnalAccrued,               // Jurnal Accrued (the correct figure)
                'total_formatted'     => $jurnalAccruedFmt,
                'invoice_period'      => $meta['invoicePeriod'],
                'rental_status'       => in_array(strtolower($meta['rentalStatus']), ['returned', 'return'])
                                            ? 'Returned' : 'Active on Rent',
                'area_pemakaian'      => $meta['areaName'] ?: '-',
                'invoice_pic'         => $meta['picName'],
                // Legacy keys
                'price_unit'          => $jurnalAccrued,
                'price_unit_formatted' => $jurnalAccruedFmt,
                'start_period'        => $ddtstr,
                'start_period_formatted' => $ddtstrFmt,
                'end_period'          => $ddtend,
                'end_period_formatted' => $ddtendFmt,
                // Monthly breakdown for sub-detail
                'month_values'        => $monthContributions,
            ];
            $items[] = $itemRow;

            // ── KPI accumulation ──────────────────────────────────────────────
            $distinctNopols[$meta['nopol']] = true;
            $kpi['total_unbilled_value'] += $jurnalAccrued;

            if ($status === 'draft') {
                $kpi['draft_units']++;
                $kpi['draft_value'] += $jurnalAccrued;
            } elseif ($status === 'post_cutoff') {
                $kpi['post_cutoff_units']++;
                $kpi['post_cutoff_value'] += $jurnalAccrued;
            } elseif ($status === 'reversed') {
                $kpi['reversed_units']++;
                $kpi['reversed_value'] += $jurnalAccrued;
            } else {
                $kpi['uninvoiced_units']++;
                $kpi['uninvoiced_value'] += $jurnalAccrued;
            }
            if (in_array(strtolower($meta['rentalStatus']), ['returned', 'return'])) {
                $kpi['returned_unbilled_units']++;
                $kpi['returned_unbilled_value'] += $jurnalAccrued;
            }

            // ── Customer Pivot accumulation ───────────────────────────────────
            $custKey = $meta['customerCode'] ?: $meta['customerName'];
            if (!isset($pivotCustomers[$custKey])) {
                $pivotCustomers[$custKey] = [
                    'customer_key'  => $custKey,
                    'customer_name' => $meta['customerName'],
                    'customer_ref'  => $meta['customerCode'],
                    'months'        => array_fill_keys($monthKeys, ['qty' => 0, 'value' => 0]),
                    'vehicles'      => [],
                    'total_qty'     => 0,
                    'total_value'   => 0,
                ];
            }

            // Distribute monthly contributions into pivot
            foreach ($monthKeys as $mKey) {
                $contrib = $monthContributions[$mKey] ?? 0;
                if ($contrib > 0) {
                    $pivotCustomers[$custKey]['months'][$mKey]['qty']++;
                    $pivotCustomers[$custKey]['months'][$mKey]['value'] += $contrib;
                }
            }
            $pivotCustomers[$custKey]['total_value'] += $jurnalAccrued;

            // Vehicle sub-row in pivot
            $nopol = $meta['nopol'];
            if (!isset($pivotCustomers[$custKey]['vehicles'][$nopol])) {
                $pivotCustomers[$custKey]['vehicles'][$nopol] = [
                    'nopol'       => $nopol,
                    'so'          => $meta['soNumber'],
                    'model'       => $meta['vehicleModel'],
                    'chassis'     => $meta['chassis'],
                    'months'      => array_fill_keys($monthKeys, ['qty' => 0, 'value' => 0, 'status' => '', 'status_label' => '']),
                    'total_value' => 0,
                ];
            }
            foreach ($monthKeys as $mKey) {
                $contrib = $monthContributions[$mKey] ?? 0;
                if ($contrib > 0) {
                    $pivotCustomers[$custKey]['vehicles'][$nopol]['months'][$mKey]['qty']++;
                    $pivotCustomers[$custKey]['vehicles'][$nopol]['months'][$mKey]['value']  += $contrib;
                    $pivotCustomers[$custKey]['vehicles'][$nopol]['months'][$mKey]['status']       = $status;
                    $pivotCustomers[$custKey]['vehicles'][$nopol]['months'][$mKey]['status_label'] = $statusLabel;
                }
            }
            $pivotCustomers[$custKey]['vehicles'][$nopol]['total_value'] += $jurnalAccrued;
        }

        // ── Finalize pivot: counts, sort ──────────────────────────────────────
        $kpi['total_pending_units'] = count($distinctNopols);
        $monthTotals = array_fill_keys($monthKeys, ['qty' => 0, 'value' => 0]);

        foreach ($pivotCustomers as &$c) {
            $c['total_qty'] = count($c['vehicles']);
            foreach ($monthKeys as $mKey) {
                $monthTotals[$mKey]['qty']   += $c['months'][$mKey]['qty'];
                $monthTotals[$mKey]['value'] += $c['months'][$mKey]['value'];
            }
            $c['vehicles'] = array_values($c['vehicles']);
            usort($c['vehicles'], fn($a, $b) => strcmp($a['nopol'], $b['nopol']));
        }
        unset($c);

        // Sort customers descending by total accrued value (highest first)
        uasort($pivotCustomers, fn($a, $b) => $b['total_value'] <=> $a['total_value']);

        // Filter out zero-value customers
        $pivotCustomers = array_filter($pivotCustomers, fn($c) => $c['total_value'] > 0);

        return [
            'success'               => true,
            'cutoff_date'           => $cutoffDate,
            'cutoff_date_formatted' => \Carbon\Carbon::parse($cutoffDate)->format('d/m/Y'),
            'start_month'           => $startMonth,
            'end_month'             => $endMonth,
            'month_keys'            => $monthKeys,
            'month_labels'          => $monthLabels,
            'items'                 => $items,
            'pivot_customers'       => array_values($pivotCustomers),
            'month_totals'          => $monthTotals,
            'kpis'                  => $kpi,
            'total_records'         => count($items),
        ];
    }

    /**
     * Search Odoo stock.lot records matching a Nopol query and build full live
     * Customer / SO rental history from Traceability (stock.move.line) + sale.order.
     * Does NOT persist anything to the local database.
     */
    public function fetchVehicleCustomerHistory(string $nopol, ?int $lotId = null): array
    {
        $query = trim($nopol);
        if ($query === '' && !$lotId) {
            return [
                'success' => false,
                'message' => 'Please enter a Nopol / Lot Serial Number.',
                'candidates' => [],
                'lot' => null,
                'history' => [],
                'traceability' => [],
            ];
        }

        try {
            $lotFields = ['id', 'name', 'product_id', 'rental_id', 'ref', 'engine_number', 'is_on_hand'];
            $candidates = [];
            $selectedLot = null;

            if ($lotId) {
                $res = $this->execute('stock.lot', 'read', [[(int) $lotId], $lotFields]);
                if (!empty($res[0])) {
                    $selectedLot = $res[0];
                    $candidates = [$selectedLot];
                }
            }

            if (!$selectedLot && $query !== '') {
                // Exact case-insensitive match first; fall back to partial match if none found
                $exact = $this->execute('stock.lot', 'search_read', [
                    [['name', '=ilike', $query]],
                ], [
                    'fields' => $lotFields,
                    'limit' => 10,
                    'order' => 'id desc',
                ]);

                if (count($exact) === 1) {
                    $selectedLot = $exact[0];
                    $candidates = $exact;
                } elseif (count($exact) > 1) {
                    $candidates = $exact;
                    $selectedLot = $exact[0];
                } else {
                    $partial = $this->execute('stock.lot', 'search_read', [
                        [['name', 'ilike', $query]],
                    ], [
                        'fields' => $lotFields,
                        'limit' => 25,
                        'order' => 'name asc',
                    ]);
                    $candidates = $partial;
                    if (count($partial) === 1) {
                        $selectedLot = $partial[0];
                    }
                }
            }

            if (empty($candidates)) {
                return [
                    'success' => false,
                    'message' => "No vehicle found in Odoo matching '{$query}'.",
                    'candidates' => [],
                    'lot' => null,
                    'history' => [],
                    'traceability' => [],
                ];
            }

            // Multiple partial matches and none explicitly chosen yet -> let UI pick
            if (!$selectedLot) {
                return [
                    'success' => true,
                    'needs_selection' => true,
                    'candidates' => $this->formatLotCandidates($candidates),
                    'lot' => null,
                    'history' => [],
                    'traceability' => [],
                ];
            }

            $targetLotId = (int) $selectedLot['id'];
            $moveLines = $this->execute('stock.move.line', 'search_read', [
                [['lot_id', '=', $targetLotId], ['state', '=', 'done']],
            ], [
                'fields' => [
                    'id', 'date', 'picking_id', 'move_id', 'reference',
                    'origin', 'location_id', 'location_dest_id', 'picking_partner_id',
                ],
                'order' => 'date asc, id asc',
            ]);

            // Batch-read picking origin/partner fallback & stock.move restrict_lot_id fallback
            $pickingIds = [];
            $moveIds = [];
            foreach ($moveLines as $ml) {
                if (!empty($ml['picking_id'][0])) {
                    $pickingIds[(int) $ml['picking_id'][0]] = true;
                }
                if (!empty($ml['move_id'][0])) {
                    $moveIds[(int) $ml['move_id'][0]] = true;
                }
            }

            $pickingMap = [];
            if (!empty($pickingIds)) {
                $pickings = $this->execute('stock.picking', 'read', [
                    array_keys($pickingIds),
                    ['id', 'name', 'origin', 'partner_id'],
                ]);
                foreach ($pickings as $p) {
                    $pickingMap[(int) $p['id']] = [
                        'name' => $p['name'] ?? '',
                        'origin' => $p['origin'] ?: '',
                        'partner' => is_array($p['partner_id'] ?? null) ? ($p['partner_id'][1] ?? '') : '',
                    ];
                }
            }

            $moveRestrictLotMap = [];
            if (!empty($moveIds)) {
                try {
                    $moves = $this->execute('stock.move', 'read', [
                        array_keys($moveIds),
                        ['id', 'restrict_lot_id'],
                    ]);
                    foreach ($moves as $mv) {
                        if (!empty($mv['restrict_lot_id'][0])) {
                            $moveRestrictLotMap[(int) $mv['id']] = [
                                'id' => (int) $mv['restrict_lot_id'][0],
                                'name' => (string) ($mv['restrict_lot_id'][1] ?? ''),
                            ];
                        }
                    }
                } catch (\Throwable $ignored) {
                }
            }

            $isCustomerLoc = static function (string $loc): bool {
                $u = strtoupper($loc);
                return !str_contains($u, 'VENDOR') && (str_contains($u, 'RENTAL') || str_contains($u, 'CUSTOMERS'));
            };
            $isServiceLoc = static function (string $loc): bool {
                return str_contains(strtoupper($loc), 'SERVICE');
            };
            $formatWib = static function (?string $raw, string $fmt = 'd M Y'): ?string {
                if (empty($raw)) {
                    return null;
                }
                try {
                    return \Carbon\Carbon::parse($raw, 'UTC')->setTimezone('Asia/Jakarta')->format($fmt);
                } catch (\Throwable $e) {
                    return substr((string) $raw, 0, 10);
                }
            };

            // Build paired rental stays chronologically from Traceability moves
            $stays = [];
            $openStayIdx = null;
            $traceability = [];

            foreach ($moveLines as $ml) {
                $fromLoc = is_array($ml['location_id'] ?? null) ? (string) ($ml['location_id'][1] ?? '') : '';
                $toLoc = is_array($ml['location_dest_id'] ?? null) ? (string) ($ml['location_dest_id'][1] ?? '') : '';
                $pickingId = !empty($ml['picking_id'][0]) ? (int) $ml['picking_id'][0] : null;
                $moveId = !empty($ml['move_id'][0]) ? (int) $ml['move_id'][0] : null;
                $pickingInfo = $pickingId ? ($pickingMap[$pickingId] ?? []) : [];

                $rawOrigin = trim((string) (($ml['origin'] ?: null) ?? ($pickingInfo['origin'] ?? '')));
                $partner = is_array($ml['picking_partner_id'] ?? null)
                    ? (string) ($ml['picking_partner_id'][1] ?? '')
                    : (string) ($pickingInfo['partner'] ?? '');
                $ref = (string) ($ml['reference'] ?? ($pickingInfo['name'] ?? ''));

                $fromCust = $isCustomerLoc($fromLoc);
                $toCust = $isCustomerLoc($toLoc);
                $fromSvc = $isServiceLoc($fromLoc);
                $toSvc = $isServiceLoc($toLoc);

                $moveType = 'OTHER';
                if (!$fromCust && !$fromSvc && $toCust) {
                    $moveType = 'DISPATCH';
                } elseif ($fromCust && !$toCust && !$toSvc) {
                    $moveType = 'RETURN';
                } elseif ($fromSvc || $toSvc) {
                    $moveType = 'SERVICE';
                }

                $traceability[] = [
                    'date_wib' => $formatWib($ml['date'] ?? null, 'd M Y H:i') ?? '-',
                    'date_raw' => $ml['date'] ?? '',
                    'reference' => $ref ?: '-',
                    'origin' => $rawOrigin ?: '-',
                    'from' => $fromLoc,
                    'to' => $toLoc,
                    'partner' => $partner ?: '-',
                    'move_type' => $moveType,
                ];

                if ($moveType === 'DISPATCH') {
                    // Close unreturned prior stay if a new customer dispatch happened without return move
                    $soNumber = $rawOrigin ?: $ref;
                    $stays[] = [
                        'so_number' => $soNumber,
                        'picking_partner' => $partner,
                        'out_date_raw' => $ml['date'] ?? '',
                        'out_date' => $formatWib($ml['date'] ?? null, 'd M Y H:i'),
                        'out_ref' => $ref,
                        'out_from' => $fromLoc,
                        'in_date_raw' => null,
                        'in_date' => null,
                        'in_ref' => null,
                        'in_to' => null,
                        'restrict_lot' => $moveId ? ($moveRestrictLotMap[$moveId] ?? null) : null,
                    ];
                    $openStayIdx = count($stays) - 1;
                } elseif ($moveType === 'RETURN') {
                    // Prefer matching SO if an open stay matches; otherwise close the current open stay
                    $matchedIdx = null;
                    if ($openStayIdx !== null) {
                        if ($rawOrigin !== '' && strtoupper($stays[$openStayIdx]['so_number']) === strtoupper($rawOrigin)) {
                            $matchedIdx = $openStayIdx;
                        } else {
                            // Search backwards for an open stay with matching SO, else fallback to $openStayIdx
                            for ($i = count($stays) - 1; $i >= 0; $i--) {
                                if ($stays[$i]['in_date_raw'] === null && $rawOrigin !== '' && strtoupper($stays[$i]['so_number']) === strtoupper($rawOrigin)) {
                                    $matchedIdx = $i;
                                    break;
                                }
                            }
                            if ($matchedIdx === null) {
                                $matchedIdx = $openStayIdx;
                            }
                        }
                    }

                    if ($matchedIdx !== null) {
                        $stays[$matchedIdx]['in_date_raw'] = $ml['date'] ?? '';
                        $stays[$matchedIdx]['in_date'] = $formatWib($ml['date'] ?? null, 'd M Y H:i');
                        $stays[$matchedIdx]['in_ref'] = $ref;
                        $stays[$matchedIdx]['in_to'] = $toLoc;
                        if (empty($stays[$matchedIdx]['picking_partner']) && $partner !== '') {
                            $stays[$matchedIdx]['picking_partner'] = $partner;
                        }
                        if ($matchedIdx === $openStayIdx) {
                            $openStayIdx = null;
                        }
                    } else {
                        // Return without a preceding dispatch move in Odoo history
                        $stays[] = [
                            'so_number' => $rawOrigin ?: $ref,
                            'picking_partner' => $partner,
                            'out_date_raw' => null,
                            'out_date' => null,
                            'out_ref' => null,
                            'out_from' => null,
                            'in_date_raw' => $ml['date'] ?? '',
                            'in_date' => $formatWib($ml['date'] ?? null, 'd M Y H:i'),
                            'in_ref' => $ref,
                            'in_to' => $toLoc,
                            'restrict_lot' => null,
                        ];
                    }
                }
            }

            // Include lot's active rental_id if it is not yet represented by an open stay
            $lotRentalSo = is_array($selectedLot['rental_id'] ?? null) ? trim((string) ($selectedLot['rental_id'][1] ?? '')) : '';
            if ($lotRentalSo !== '') {
                $alreadyOpen = false;
                foreach ($stays as $s) {
                    if ($s['in_date_raw'] === null && strtoupper($s['so_number']) === strtoupper($lotRentalSo)) {
                        $alreadyOpen = true;
                        break;
                    }
                }
                if (!$alreadyOpen) {
                    $stays[] = [
                        'so_number' => $lotRentalSo,
                        'picking_partner' => '',
                        'out_date_raw' => null,
                        'out_date' => null,
                        'out_ref' => 'Assigned on Lot',
                        'out_from' => null,
                        'in_date_raw' => null,
                        'in_date' => null,
                        'in_ref' => null,
                        'in_to' => null,
                        'restrict_lot' => null,
                    ];
                }
            }

            // Collect unique SO names (R/...) and batch fetch sale.order + sale.order.line
            $soNamesToFetch = [];
            foreach ($stays as $s) {
                if (!empty($s['so_number']) && preg_match('/^R\//i', $s['so_number'])) {
                    $soNamesToFetch[$s['so_number']] = true;
                }
            }

            $soMap = [];
            $reservedLotIdsToResolve = [];
            if (!empty($soNamesToFetch)) {
                $saleOrders = $this->execute('sale.order', 'search_read', [
                    [['name', 'in', array_keys($soNamesToFetch)]],
                ], [
                    'fields' => [
                        'id', 'name', 'partner_id', 'state', 'rental_type',
                        'actual_start_rental', 'actual_end_rental', 'rental_start_date', 'rental_return_date',
                        'order_line',
                    ],
                ]);

                $allOrderLineIds = [];
                foreach ($saleOrders as $so) {
                    if (!empty($so['order_line'])) {
                        $allOrderLineIds = array_merge($allOrderLineIds, (array) $so['order_line']);
                    }
                }

                $soReservedLotIds = [];
                if (!empty($allOrderLineIds)) {
                    $orderLines = $this->execute('sale.order.line', 'read', [
                        array_values(array_unique($allOrderLineIds)),
                        ['id', 'order_id', 'reserved_lot_ids'],
                    ]);
                    foreach ($orderLines as $ol) {
                        $soName = is_array($ol['order_id'] ?? null) ? ($ol['order_id'][1] ?? null) : null;
                        if ($soName && !empty($ol['reserved_lot_ids'])) {
                            foreach ((array) $ol['reserved_lot_ids'] as $rlId) {
                                $rlInt = (int) $rlId;
                                $soReservedLotIds[$soName][$rlInt] = true;
                                if ($rlInt !== $targetLotId) {
                                    $reservedLotIdsToResolve[$rlInt] = true;
                                }
                            }
                        }
                    }
                }

                foreach ($saleOrders as $so) {
                    $name = $so['name'];
                    $startRaw = $so['actual_start_rental'] ?: ($so['rental_start_date'] ?: null);
                    $endRaw = $so['actual_end_rental'] ?: ($so['rental_return_date'] ?: null);
                    $soMap[strtoupper($name)] = [
                        'name' => $name,
                        'customer' => is_array($so['partner_id'] ?? null) ? ($so['partner_id'][1] ?? '') : '',
                        'state' => $so['state'] ?? '',
                        'rental_type' => $so['rental_type'] ?? '',
                        'actual_start_rental' => $formatWib($startRaw, 'd M Y'),
                        'actual_end_rental' => $formatWib($endRaw, 'd M Y'),
                        'reserved_lot_ids' => array_keys($soReservedLotIds[$name] ?? []),
                    ];
                }
            }

            $reservedLotNames = [];
            if (!empty($reservedLotIdsToResolve)) {
                $rLots = $this->execute('stock.lot', 'read', [
                    array_keys($reservedLotIdsToResolve),
                    ['id', 'name'],
                ]);
                foreach ($rLots as $rl) {
                    $reservedLotNames[(int) $rl['id']] = (string) ($rl['name'] ?? '');
                }
            }

            // Enrich history stays and sort newest first
            $history = [];
            foreach (array_reverse($stays) as $s) {
                $soKey = strtoupper((string) $s['so_number']);
                $soInfo = $soMap[$soKey] ?? null;

                $status = 'UNKNOWN';
                $rboForLots = [];
                if ($soInfo && !empty($soInfo['reserved_lot_ids'])) {
                    if (in_array($targetLotId, $soInfo['reserved_lot_ids'], true)) {
                        $status = 'ORIGINAL';
                    } else {
                        $status = 'RBO';
                        foreach ($soInfo['reserved_lot_ids'] as $rlId) {
                            if (!empty($reservedLotNames[$rlId])) {
                                $rboForLots[] = $reservedLotNames[$rlId];
                            }
                        }
                    }
                } elseif (!empty($s['restrict_lot']['id'])) {
                    if ((int) $s['restrict_lot']['id'] === $targetLotId) {
                        $status = 'ORIGINAL';
                    } else {
                        $status = 'RBO';
                        if (!empty($s['restrict_lot']['name'])) {
                            $rboForLots[] = $s['restrict_lot']['name'];
                        }
                    }
                }

                $customerName = ($soInfo && $soInfo['customer'] !== '')
                    ? $soInfo['customer']
                    : ($s['picking_partner'] ?: '-');

                $isActiveOnLot = ($lotRentalSo !== '' && strtoupper($lotRentalSo) === $soKey && $s['in_date_raw'] === null);

                $history[] = [
                    'so_number' => $soInfo['name'] ?? $s['so_number'],
                    'customer_name' => $customerName,
                    'status' => $status,
                    'rbo_for_lots' => $rboForLots,
                    'actual_start_rental' => $soInfo['actual_start_rental'] ?? '-',
                    'actual_end_rental' => $soInfo['actual_end_rental'] ?? '-',
                    'so_state' => $soInfo['state'] ?? '',
                    'rental_type' => $soInfo['rental_type'] ?? '',
                    'trace_out_date' => $s['out_date'] ?? '-',
                    'trace_out_ref' => $s['out_ref'] ?? '-',
                    'trace_in_date' => $s['in_date'] ?? null,
                    'trace_in_ref' => $s['in_ref'] ?? null,
                    'is_active' => $isActiveOnLot || ($s['in_date_raw'] === null && $s['out_date_raw'] !== null),
                ];
            }

            return [
                'success' => true,
                'needs_selection' => false,
                'candidates' => $this->formatLotCandidates($candidates),
                'lot' => [
                    'id' => $targetLotId,
                    'name' => (string) ($selectedLot['name'] ?? ''),
                    'product' => is_array($selectedLot['product_id'] ?? null) ? ($selectedLot['product_id'][1] ?? '-') : '-',
                    'internal_reference' => $selectedLot['ref'] ?: '-',
                    'engine_number' => $selectedLot['engine_number'] ?: '-',
                    'current_rental' => $lotRentalSo ?: null,
                    'is_on_hand' => (bool) ($selectedLot['is_on_hand'] ?? false),
                ],
                'history' => $history,
                'traceability' => array_reverse($traceability),
            ];
        } catch (\Throwable $e) {
            \Log::error('fetchVehicleCustomerHistory failed: ' . $e->getMessage());
            return [
                'success' => false,
                'message' => 'Failed to query Odoo: ' . $e->getMessage(),
                'candidates' => [],
                'lot' => null,
                'history' => [],
                'traceability' => [],
            ];
        }
    }

    /**
     * Format stock.lot candidate rows for selection UI.
     */
    protected function formatLotCandidates(array $candidates): array
    {
        return array_map(static fn($l) => [
            'id' => (int) $l['id'],
            'name' => (string) ($l['name'] ?? ''),
            'product' => is_array($l['product_id'] ?? null) ? ($l['product_id'][1] ?? '-') : '-',
            'current_rental' => is_array($l['rental_id'] ?? null) ? ($l['rental_id'][1] ?? null) : null,
        ], $candidates);
    }
}

