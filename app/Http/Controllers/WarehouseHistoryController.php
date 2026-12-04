<?php

namespace App\Http\Controllers;

use App\Services\OdooService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class WarehouseHistoryController extends Controller
{
    public function __construct(protected OdooService $odooService)
    {
    }

    /**
     * Live search Nopol in Odoo and display Customer & Traceability history (no local DB writes).
     */
    public function index(Request $request)
    {
        $nopol = trim((string) $request->input('nopol', ''));
        $lotId = $request->filled('lot_id') ? (int) $request->input('lot_id') : null;

        $result = null;
        if ($nopol !== '' || $lotId) {
            $result = $this->odooService->fetchVehicleCustomerHistory($nopol, $lotId);
        }

        return view('warehouse.history_mobil', [
            'nopol' => $nopol,
            'lotId' => $lotId,
            'result' => $result,
        ]);
    }

    /**
     * Fast local autocomplete suggestions from synced items table (zero Odoo calls while typing).
     */
    public function suggest(Request $request)
    {
        $q = trim((string) $request->input('q', ''));
        if (strlen($q) < 2) {
            return response()->json([]);
        }

        $rows = DB::table('items')
            ->select('lot_number', 'product', 'internal_reference')
            ->whereNotNull('lot_number')
            ->where('lot_number', '!=', '')
            ->where('lot_number', 'like', '%' . $q . '%')
            ->orderByRaw('CASE WHEN lot_number LIKE ? THEN 0 ELSE 1 END', [$q . '%'])
            ->orderBy('lot_number')
            ->orderByRaw("CASE WHEN internal_reference IS NOT NULL AND internal_reference != '' THEN 0 ELSE 1 END")
            ->limit(36)
            ->get()
            ->unique(fn($r) => strtoupper(trim($r->lot_number)))
            ->take(12)
            ->values();

        return response()->json($rows);
    }
}
