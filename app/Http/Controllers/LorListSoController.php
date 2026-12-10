<?php

namespace App\Http\Controllers;

use App\Models\LorSmdSoBatch;
use App\Models\LorSmdSoItem;
use App\Models\Item;
use App\Services\LorListSoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class LorListSoController extends Controller
{
    protected LorListSoService $service;

    public function __construct(LorListSoService $service)
    {
        $this->service = $service;
    }

    /**
     * Display the main List SO page (Unprinted Queue & Batch History)
     */
    public function index(Request $request)
    {
        $user = auth()->user();
        if (!$user->canViewListSo()) {
            abort(403, 'Unauthorized access to List SO.');
        }

        $salesManager = $request->input('sales_manager', $request->input('sales_team'));
        $activeTab = $request->input('tab', 'queue');
        $historySearch = trim((string) $request->input('history_search', ''));

        // Fetch unprinted items grouped by the 6 categories (filtered by Sales Manager)
        $grouped = $this->service->getUnprintedGrouped($salesManager, $user);

        // Sales Managers list
        $salesManagers = LorListSoService::getSalesManagers();

        // Fetch past print batches for History Tab (including individual SO items for inspection & per-SO reset)
        $batchQuery = LorSmdSoBatch::with([
            'printedBy',
            'items' => fn($q) => $q->orderBy('transaction_type')->orderBy('so_number')->orderBy('id'),
        ])->latest('printed_at');
        if (!empty($salesManager) && $salesManager !== 'all') {
            $batchQuery->where(function($q) use ($salesManager) {
                $q->where('sales_team', 'like', $salesManager . '%')->orWhere('sales_team', 'ALL TEAMS');
            });
        }
        if ($historySearch !== '') {
            $term = "%{$historySearch}%";
            $batchQuery->where(function($q) use ($term) {
                $q->where('batch_no', 'like', $term)
                  ->orWhere('printed_by_name', 'like', $term)
                  ->orWhereHas('items', function($iq) use ($term) {
                      $iq->where('so_number', 'like', $term)
                         ->orWhere('customer_name', 'like', $term)
                         ->orWhere('reserved_lot', 'like', $term)
                         ->orWhere('rbo', 'like', $term)
                         ->orWhere('source_doc', 'like', $term);
                  });
            });
        }
        $batches = $batchQuery->paginate(15);

        return view('lor.list_so.index', [
            'grouped'         => $grouped,
            'batches'         => $batches,
            'salesManagers'   => $salesManagers,
            'selectedManager' => $salesManager,
            'activeTab'       => $activeTab,
            'historySearch'   => $historySearch,
            'totalUnprinted'  => $grouped['total_count'],
        ]);
    }

    /**
     * Trigger manual Odoo synchronization
     */
    public function sync(Request $request)
    {
        $user = auth()->user();
        if (!$user->canViewListSo()) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized.'], 403);
        }

        $targetDate = $request->input('target_date', date('Y-m-d'));
        $dateFrom = $request->input('date_from', $targetDate);
        $dateTo = $request->input('date_to', $targetDate);
        $salesManager = $request->input('sales_manager', $request->input('sales_team'));

        try {
            $res = $this->service->syncFromOdoo($dateFrom, $dateTo, $salesManager);
            return response()->json([
                'status'  => 'success',
                'message' => sprintf(
                    'Sync complete! %d orders retrieved (%d new, %d updated).',
                    $res['synced'],
                    $res['new'],
                    $res['updated']
                ),
                'details' => $res,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Sync failed: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Preview PDF of current unprinted items without printing or modifying database
     */
    public function previewPdf(Request $request)
    {
        $user = auth()->user();
        if (!$user->canViewListSo()) {
            abort(403, 'Unauthorized access to List SO.');
        }

        $salesManager = $request->input('sales_manager', $request->input('sales_team'));
        $rawItemIds = $request->input('item_ids');
        $itemIds = null;
        if (!empty($rawItemIds)) {
            $itemIds = is_array($rawItemIds) ? $rawItemIds : explode(',', $rawItemIds);
            $itemIds = array_filter(array_map('intval', $itemIds));
        }

        try {
            if ($request->input('format') === 'pdf') {
                $pdfOutput = $this->service->generatePreviewPdf($salesManager, $user, $itemIds);
                return response($pdfOutput, 200, [
                    'Content-Type'        => 'application/pdf',
                    'Content-Disposition' => 'inline; filename="PREVIEW_LIST_SO.pdf"',
                ]);
            }

            // Direct clean HTML preview: immune to Adobe Acrobat extension & browser PDF toolbars
            $htmlOutput = $this->service->generatePreviewHtml($salesManager, $user, $itemIds);
            return response($htmlOutput, 200, [
                'Content-Type' => 'text/html; charset=UTF-8',
            ]);
        } catch (\Exception $e) {
            return response('Gagal membuat preview: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Generate PDF and mark selected unprinted items as PRINTED in a new Batch
     */
    public function printBatch(Request $request)
    {
        $user = auth()->user();
        if (!$user->canViewListSo()) {
            abort(403, 'Unauthorized.');
        }

        $salesManager = $request->input('sales_manager', $request->input('sales_team'));
        $rawItemIds = $request->input('item_ids');
        $itemIds = [];
        if (!empty($rawItemIds)) {
            $itemIds = is_array($rawItemIds) ? $rawItemIds : explode(',', $rawItemIds);
            $itemIds = array_filter(array_map('intval', $itemIds));
        }

        // If no explicit item IDs provided, take all currently unprinted items for this manager
        if (empty($itemIds)) {
            $unprinted = $this->service->getUnprintedGrouped($salesManager, $user);
            $itemIds = $unprinted['all_items']->pluck('id')->toArray();
        }

        if (empty($itemIds)) {
            return redirect()->back()->with('error', 'Tidak ada antrean SO untuk dicetak.');
        }

        try {
            $result = $this->service->createPrintBatch((array)$itemIds, $user, $salesManager);

            // Stream / Download PDF directly
            return response($result['pdf_output'], 200, [
                'Content-Type'        => 'application/pdf',
                'Content-Disposition' => sprintf('attachment; filename="%s"', $result['filename']),
            ]);
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'Gagal membuat dokumen PDF: ' . $e->getMessage());
        }
    }

    /**
     * Download past batch PDF from history with DUPLIKAT stamp
     */
    public function downloadBatchPdf($id)
    {
        $user = auth()->user();
        if (!$user->canViewListSo()) {
            abort(403, 'Unauthorized.');
        }

        $batch = LorSmdSoBatch::find($id);
        if (!$batch) {
            return redirect()->route('lor.list-so')->with('success', 'Batch tersebut sudah di-reset dan dikembalikan ke Antrean Cetak.');
        }

        try {
            $result = $this->service->reprintBatchPdf($id, $user);

            return response($result['pdf_output'], 200, [
                'Content-Type'        => 'application/pdf',
                'Content-Disposition' => sprintf('attachment; filename="%s"', $result['filename']),
            ]);
        } catch (\Exception $e) {
            if ($batch->pdf_path && Storage::disk('public')->exists($batch->pdf_path)) {
                return Storage::disk('public')->download($batch->pdf_path, sprintf('%s.pdf', $batch->batch_no));
            }
            abort(404, 'PDF file not found in storage: ' . $e->getMessage());
        }
    }

    /**
     * Preview an existing batch document in modal HTML
     */
    public function previewBatch($id)
    {
        $user = auth()->user();
        if (!$user->canViewListSo() && !$user->isItAdmin()) {
            abort(403, 'Unauthorized access to List SO.');
        }

        try {
            $htmlOutput = $this->service->generateBatchPreviewHtml((int)$id);
            return response($htmlOutput, 200, [
                'Content-Type' => 'text/html; charset=UTF-8',
            ]);
        } catch (\Exception $e) {
            return response('Gagal memuat preview batch: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Reset a batch back to unprinted queue and remove batch record
     */
    public function resetBatch($id)
    {
        $user = auth()->user();
        if (!$user->canViewListSo() && !$user->isItAdmin()) {
            abort(403, 'Anda tidak memiliki wewenang untuk me-reset batch cetakan.');
        }

        $batch = LorSmdSoBatch::find($id);
        if (!$batch) {
            return redirect()->route('lor.list-so')->with('success', 'Batch tersebut sudah di-reset dan dikembalikan ke Antrean Cetak.');
        }
        $batchNo = $batch->batch_no;

        // 1. Delete any non-rental SOs (like S/... Sold Out) that were mistakenly stored
        LorSmdSoItem::where('batch_id', $batch->id)
            ->where('so_number', 'not like', 'R/%')
            ->delete();

        // Also clean up any unprinted non-rental items
        LorSmdSoItem::where('so_number', 'not like', 'R/%')->where('is_printed', false)->delete();

        // 2. Return valid rental items in this batch to unprinted queue
        $updatedCount = LorSmdSoItem::where('batch_id', $batch->id)->update([
            'is_printed' => false,
            'batch_id'   => null,
        ]);

        // 2. Delete stored PDF file if exists
        if ($batch->pdf_path && Storage::disk('public')->exists($batch->pdf_path)) {
            Storage::disk('public')->delete($batch->pdf_path);
        }

        // 3. Delete batch record
        $batch->delete();

        return redirect()->route('lor.list-so')->with('success', sprintf(
            'Batch %s berhasil di-reset! %d SO telah dikembalikan ke Antrean Cetak.',
            $batchNo,
            $updatedCount
        ));
    }

    /**
     * Reset a single SO item from a printed batch back to the unprinted queue
     * without disturbing the remaining items in that batch.
     */
    public function resetItem(Request $request, $batchId, $itemId)
    {
        $user = auth()->user();
        if (!$user->canViewListSo() && !$user->isItAdmin()) {
            abort(403, 'Anda tidak memiliki wewenang untuk me-reset SO.');
        }

        $batch = LorSmdSoBatch::find($batchId);
        $item = $batch ? LorSmdSoItem::where('batch_id', $batch->id)->find($itemId) : null;
        if (!$batch || !$item) {
            return redirect()->route('lor.list-so', array_filter([
                'tab'            => 'history',
                'sales_manager'  => $request->input('sales_manager'),
                'history_search' => $request->input('history_search'),
            ]))->with('success', 'SO tersebut sudah dikembalikan ke Antrean Cetak.');
        }
        $soNumber = $item->so_number;
        $batchNo = $batch->batch_no;

        $item->update([
            'is_printed' => false,
            'batch_id'   => null,
        ]);

        $remainingCount = LorSmdSoItem::where('batch_id', $batch->id)->count();
        if ($remainingCount <= 0) {
            if ($batch->pdf_path && Storage::disk('public')->exists($batch->pdf_path)) {
                Storage::disk('public')->delete($batch->pdf_path);
            }
            $batch->delete();
            $message = sprintf(
                'SO %s telah dikembalikan ke Antrean Cetak! Batch %s dihapus karena tidak tersisa SO di dalamnya.',
                $soNumber,
                $batchNo
            );
        } else {
            $batch->update(['total_so' => $remainingCount]);
            $message = sprintf(
                'SO %s berhasil dikembalikan ke Antrean Cetak dari batch %s (tersisa %d SO di batch tersebut).',
                $soNumber,
                $batchNo,
                $remainingCount
            );
        }

        return redirect()->route('lor.list-so', array_filter([
            'tab'            => 'history',
            'sales_manager'  => $request->input('sales_manager'),
            'history_search' => $request->input('history_search'),
        ]))->with('success', $message);
    }
}
