<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Item;
use App\Models\History;
use App\Services\SummaryGenerator;
use App\Services\InventoryService;
use App\Constants\Location;
use Maatwebsite\Excel\Facades\Excel;

class DashboardController extends Controller
{
    public function index()
    {
        $user = auth()->user();
        if ($user && !$user->hasMenuPermission('dashboard')) {
            if ($user->canViewStockNasional()) {
                return redirect()->route('stock-nasional');
            }
            if ($user->canAccessSmd()) {
                return redirect()->route('lor.smd');
            }
            if ($user->hasMenuPermission('crm')) {
                return redirect()->route('crm.index');
            }
            if ($user->hasMenuPermission('lor')) {
                return redirect()->route('lor.index');
            }
            if ($user->hasMenuPermission('rental-pairs')) {
                return redirect()->route('rental.pairs');
            }
            if ($user->hasMenuPermission('total-stock')) {
                return redirect()->route('total.stock');
            }
            if ($user->hasMenuPermission('in-stock')) {
                return redirect()->route('details', ['category' => 'in_stock']);
            }
            if ($user->hasMenuPermission('active-rentals')) {
                return redirect()->route('details', ['category' => 'active_rentals']);
            }
            if ($user->hasMenuPermission('in-service')) {
                return redirect()->route('details', ['category' => 'in_service']);
            }
            if ($user->hasMenuPermission('disposal')) {
                return redirect()->route('disposal.index');
            }
            if ($user->hasMenuPermission('surat-kuasa')) {
                return redirect()->route('surat-kuasa.index');
            }
            if ($user->canAccessAccountingReport()) {
                if ($user->canViewSummaryRentedVehicle()) {
                    return redirect()->route('accounting.summary-rented-vehicle');
                }
                if ($user->canViewUninvoicedAccounting()) {
                    return redirect()->route('accounting.uninvoiced');
                }
            }
            if ($user->hasMenuPermission('history-mobil')) {
                return redirect()->route('warehouse.history-mobil');
            }
            abort(403, 'Access Denied: You do not have permission to view any dashboard pages.');
        }

        // Get latest summary from History
        $latest = History::orderBy('snapshot_date', 'desc')->first();
        
        $summary = $latest ? $latest->summary_json : null;
        if (!$summary) {
            // Empty state
             return view('dashboard', ['summary' => null, 'metadata' => null, 'history' => [], 'reserveRentalData' => [], 'stockByRentalStatus' => []]);
        }
        
        // Dynamic summary override for branch filtering
        $activeBranch = session('active_hq_branch');
        $user = auth()->user();
        $isBranchScoped = ($user && !$user->isItAdmin() && !$user->isNationwide()) || ($activeBranch && $activeBranch !== 'ALL');
        
        if ($isBranchScoped) {
            $baseQuery = Item::forUserBranch();
            $today = now()->format('Y-m-d');
            
            $sdpStock = (clone $baseQuery)->where('is_vendor_rent', false)->count();
            $vendorRent = (clone $baseQuery)->where('is_vendor_rent', true)->count();
            
            $inStockTotal = (clone $baseQuery)->where('in_stock', true)->count();
            $rentedTotal = (clone $baseQuery)->where('location', Location::RENTAL_CUSTOMER)->where('is_sold', false)->count();
            
            $extServiceTotal = (clone $baseQuery)->where('location', 'like', Location::SERVICE_EXTERNAL . '%')->count();
            $intServiceTotal = (clone $baseQuery)->where('location', Location::SERVICE_INTERNAL)->count();
            $insServiceTotal = (clone $baseQuery)->where('location', 'like', Location::INSURANCE . '%')->count();
            
            $summary['sdp_stock'] = $sdpStock;
            $summary['vendor_rent'] = $vendorRent;
            $summary['total_active_stock'] = $sdpStock + $vendorRent;
            
            // In Stock Breakdown
            $pureStock = (clone $baseQuery)->where('in_stock', true)->where(function($q) {
                $q->whereNull('rental_id')->orWhere('rental_id', '');
            })->count();

            $reserve = (clone $baseQuery)->where('in_stock', true)->whereNotNull('rental_id')->where('rental_id', '!=', '')->where('actual_start_rental', '>', $today)->count();

            $origRepl = (clone $baseQuery)->where('in_stock', true)->whereNotNull('rental_id')->where('rental_id', '!=', '')->where(function($q) use ($today) {
                $q->whereNull('actual_start_rental')->orWhere('actual_start_rental', '<=', $today);
            })->where('rental_id_count', '>', 1)->count();

            $origNoRepl = (clone $baseQuery)->where('in_stock', true)->whereNotNull('rental_id')->where('rental_id', '!=', '')->where(function($q) use ($today) {
                $q->whereNull('actual_start_rental')->orWhere('actual_start_rental', '<=', $today);
            })->where(function($q) {
                $q->whereNull('rental_id_count')->orWhere('rental_id_count', '<=', 1);
            })->count();

            $locations = (clone $baseQuery)->where('in_stock', true)->selectRaw('location, count(*) as cnt')->groupBy('location')->pluck('cnt', 'location')->toArray();

            $summary['in_stock'] = [
                'total' => $inStockTotal,
                'rental_status' => [
                    'pure_stock' => $pureStock,
                    'reserve' => $reserve,
                    'original_with_replace' => $origRepl,
                    'original_without_replace' => $origNoRepl,
                ],
                'details' => [
                    'locations' => $locations
                ]
            ];

            // Rented In Customer Breakdown
            $rentedVendor = (clone $baseQuery)->where('location', Location::RENTAL_CUSTOMER)->where('is_vendor_rent', true)->count();
            $rentedOrigCustomer = (clone $baseQuery)->where('location', Location::RENTAL_CUSTOMER)->where('is_vendor_rent', false)->whereColumn('lot_number', 'reserved_lot')->count();
            $rentedReplService = (clone $baseQuery)->where('location', Location::RENTAL_CUSTOMER)->where('is_vendor_rent', false)->whereColumn('lot_number', '!=', 'reserved_lot')->where('vehicle_role', 'Replacement Service')->count();
            $rentedReplRbo = (clone $baseQuery)->where('location', Location::RENTAL_CUSTOMER)->where('is_vendor_rent', false)->whereColumn('lot_number', '!=', 'reserved_lot')->where('vehicle_role', 'Replacement RBO')->count();
            $rentedCheckPos = (clone $baseQuery)->where('location', Location::RENTAL_CUSTOMER)
                ->where('is_vendor_rent', false)
                ->where(function($q) {
                    $q->whereNull('rental_id')
                      ->orWhere('rental_id', '');
                })->count();

            $summary['rented_in_customer'] = [
                'total' => $rentedTotal,
                'details' => [
                    'Vendor Rent' => $rentedVendor,
                    'Original in Customer' => $rentedOrigCustomer,
                    'Replacement - Service' => $rentedReplService,
                    'Replacement - RBO' => $rentedReplRbo,
                    'Check Rent position' => $rentedCheckPos,
                ]
            ];

            // Service Breakdown
            $summary['stock_external_service'] = [
                'total' => $extServiceTotal,
                'details' => [
                    'Original with Replace' => (clone $baseQuery)->where('location', 'like', Location::SERVICE_EXTERNAL . '%')->whereColumn('lot_number', 'reserved_lot')->where('rental_id_count', '>', 1)->count(),
                    'Original without Replace' => (clone $baseQuery)->where('location', 'like', Location::SERVICE_EXTERNAL . '%')->whereColumn('lot_number', 'reserved_lot')->where('rental_id_count', 1)->count(),
                    'Rented Replacement' => (clone $baseQuery)->where('location', 'like', Location::SERVICE_EXTERNAL . '%')->whereColumn('lot_number', '!=', 'reserved_lot')->count(),
                    'Stock in External Service' => (clone $baseQuery)->where('location', 'like', Location::SERVICE_EXTERNAL . '%')->whereNull('rental_id')->count(),
                ]
            ];

            $summary['stock_internal_service'] = [
                'total' => $intServiceTotal,
                'details' => [
                    'Original with Replace' => (clone $baseQuery)->where('location', Location::SERVICE_INTERNAL)->whereColumn('lot_number', 'reserved_lot')->where('rental_id_count', '>', 1)->count(),
                    'Original without Replace' => (clone $baseQuery)->where('location', Location::SERVICE_INTERNAL)->whereColumn('lot_number', 'reserved_lot')->where('rental_id_count', 1)->count(),
                    'Rented Replacement' => (clone $baseQuery)->where('location', Location::SERVICE_INTERNAL)->whereColumn('lot_number', '!=', 'reserved_lot')->count(),
                    'Stock in Internal Service' => (clone $baseQuery)->where('location', Location::SERVICE_INTERNAL)->whereNull('rental_id')->count(),
                ]
            ];

            $summary['stock_insurance'] = [
                'total' => $insServiceTotal,
                'details' => [
                    'Original with Replace' => (clone $baseQuery)->where('location', 'like', Location::INSURANCE . '%')->whereColumn('lot_number', 'reserved_lot')->where('rental_id_count', '>', 1)->count(),
                    'Original without Replace' => (clone $baseQuery)->where('location', 'like', Location::INSURANCE . '%')->whereColumn('lot_number', 'reserved_lot')->where('rental_id_count', 1)->count(),
                    'Rented Replacement' => (clone $baseQuery)->where('location', 'like', Location::INSURANCE . '%')->whereColumn('lot_number', '!=', 'reserved_lot')->count(),
                    'Stock in Insurance' => (clone $baseQuery)->where('location', 'like', Location::INSURANCE . '%')->whereNull('rental_id')->count(),
                ]
            ];
        }
        
        // Calculate Rental Pairs Count dynamically (scoped by branch query!)
        $pairItems = Item::forUserBranch()->where('is_sold', false)->whereNotNull('rental_id')->where('rental_id', '!=', '')->get(['rental_id']);
        $summary['rental_pairs_count'] = $pairItems->groupBy('rental_id')->filter(fn($grp) => $grp->count() > 1)->count();

        // Calculate Check Rent Position dynamically (scoped by branch query!)
        $rentedCheckPosDynamic = Item::forUserBranch()->where('location', Location::RENTAL_CUSTOMER)
            ->where('is_vendor_rent', false)
            ->where(function($q) {
                $q->whereNull('rental_id')
                  ->orWhere('rental_id', '');
            })->count();
        $summary['rented_in_customer']['details']['Check Rent position'] = $rentedCheckPosDynamic;

        // Metadata mock for compatibility (or fetch from DB updated_at)
        $metadata = ['imported_at' => $latest->updated_at->format('Y-m-d H:i:s')];
        
        // History for charts
        $history = History::orderBy('snapshot_date', 'asc')->take(30)->get()->map(function($h) {
            return [
                'date' => $h->snapshot_date,
                'sdp_stock' => $h->sdp_stock,
                'in_stock' => $h->in_stock,
                'rented' => $h->rented,
                'in_service' => $h->in_service,
            ];
        })->toArray();
        
        // --- DYNAMIC CALCULATIONS (DB) ---
        $today = now()->format('Y-m-d');
        
        // Reserve Rental: Has rental_id but start date > today
        $reserveRentalData = [
            'count' => Item::forUserBranch()->whereNotNull('rental_id')->where('actual_start_rental', '>', $today)->count(),
            'items' => Item::forUserBranch()->whereNotNull('rental_id')->where('actual_start_rental', '>', $today)->take(20)->get()->toArray(),
        ];
        
        // Pure Stock: InStock=1, RentalID=null or empty
        $pureStock = Item::forUserBranch()->where('in_stock', true)->where(function($q) {
            $q->whereNull('rental_id')->orWhere('rental_id', '');
        })->count();
        
        // Original Stock: InStock=1, RentalID!=null, Start <= Today (Active)
        $originalStock = Item::forUserBranch()->where('in_stock', true)
                             ->whereNotNull('rental_id')
                             ->where('actual_start_rental', '<=', $today)
                             ->count();
                             
        // Reserve Stock: InStock=1, RentalID!=null, Start > Today (Future)
        $reserveStock = Item::forUserBranch()->where('in_stock', true)
                            ->whereNotNull('rental_id')
                            ->where('actual_start_rental', '>', $today)
                            ->count();
        
        $stockByRentalStatus = [
            'pure_stock' => $pureStock,
            'original' => $originalStock,
            'reserve' => $reserveStock,
        ];

        // --- Active Rental Logic ---
        // Exclude RESERVE (future start date) from all Active Rental calculations
        // 1. Rented In Customer - need to recalculate excluding reserve
        $activeCustomer = Item::forUserBranch()->where('location', Location::RENTAL_CUSTOMER)
                              ->where('is_sold', false)
                              ->where(function($q) use ($today) {
                                  $q->whereNull('actual_start_rental')
                                    ->orWhere('actual_start_rental', '<=', $today);
                              })
                              ->count();
        
        // 2. In Stock Active (Original w/o Replace, Count=1, NOT Reserve)
        $inStockActive = Item::forUserBranch()->where('in_stock', true)
                             ->whereColumn('lot_number', 'reserved_lot')
                             ->whereNotNull('rental_id')
                             ->where('rental_id_count', 1)
                             ->where(function($q) use ($today) {
                                 $q->whereNull('actual_start_rental')
                                   ->orWhere('actual_start_rental', '<=', $today);
                             })
                             ->count();
        
        // 3. In Service Active (Original w/o Replace, Count=1, NOT Reserve)
        // Group by type for detail view (Ext, Int, Ins)
        $serviceActiveQuery = function($q) use ($today) {
             $q->whereColumn('lot_number', 'reserved_lot')
               ->whereNotNull('rental_id')
               ->where('rental_id_count', 1)
               ->where(function($sub) use ($today) {
                   $sub->whereNull('actual_start_rental')
                       ->orWhere('actual_start_rental', '<=', $today);
               });
        };

        $inServiceActiveExt = Item::forUserBranch()->where('location', 'like', Location::SERVICE_EXTERNAL . '%')->tap($serviceActiveQuery)->count();
        $inServiceActiveInt = Item::forUserBranch()->where('location', Location::SERVICE_INTERNAL)->tap($serviceActiveQuery)->count();
        $inServiceActiveIns = Item::forUserBranch()->where('location', 'like', Location::INSURANCE . '%')->tap($serviceActiveQuery)->count();
        
        // 4. Overdue Rentals - Still at customer but actual_end_rental is today or past (includes today's end)
        $overdueRentals = Item::forUserBranch()->where('location', Location::RENTAL_CUSTOMER)
                              ->where('is_sold', false)
                              ->whereNotNull('actual_end_rental')
                              ->whereDate('actual_end_rental', '<=', $today)
                              ->count();
        
        $activeRentalData = [
            'total' => $activeCustomer + $inStockActive + $inServiceActiveExt + $inServiceActiveInt + $inServiceActiveIns,
            'customer' => $activeCustomer,
            'stock' => $inStockActive,
            'service' => [
                'total' => $inServiceActiveExt + $inServiceActiveInt + $inServiceActiveIns,
                'external' => $inServiceActiveExt,
                'internal' => $inServiceActiveInt,
                'insurance' => $inServiceActiveIns
            ],
            'overdue' => $overdueRentals
        ];

        $dashboardLayout = \App\Models\Setting::get('dashboard_layout', 'kpi_progress');
        $showHistory = \App\Models\Setting::get('dashboard_show_history', 'true') === 'true';

        return view('dashboard', compact('summary', 'metadata', 'history', 'reserveRentalData', 'stockByRentalStatus', 'activeRentalData', 'dashboardLayout', 'showHistory'));
    }
    
    public function summary()
    {
        return view('summary');
    }
    
    public function upload(Request $request, SummaryGenerator $generator)
    {
        $request->validate([
            'file' => 'required|mimes:xlsx,xls,csv',
        ]);

        // $file = $request->file('file')->getRealPath(); // This fails because no extension
        $file = $request->file('file');
        
        // Generate summary and items array from Excel
        $result = $generator->generate($file);
        
        // Save to Database
        $generator->saveToDatabase($result['items'], $result['summary']);

        return redirect()->back()->with('success', 'Data imported successfully.');
    }

    public function print()
    {
        $latest = History::orderBy('snapshot_date', 'desc')->first();
        $summary = $latest ? $latest->summary_json : null;
        
        if (!$summary) {
            return redirect()->route('dashboard');
        }

        $metadata = ['imported_at' => $latest->updated_at->format('Y-m-d H:i:s')];

        return view('print', compact('summary', 'metadata'));
    }

    public function details(Request $request, InventoryService $inventory)
    {
        $category = $request->query('category');
        $sub = $request->query('sub');
        $searchQuery = $request->query('q');
        
        $query = $this->buildFilterQuery($inventory, $category, $sub, $searchQuery);
        $items = $query->select([
            'id',
            'lot_number',
            'product',
            'internal_reference',
            'engine_number',
            'year',
            'vendor_unit',
            'location',
            'on_hand_quantity',
            'is_vendor_rent',
            'current_customer',
            'last_customer',
            'warehouse',
            'sales_team',
            'rental_id',
            'rental_type',
            'contract_ref',
            'actual_start_rental',
            'actual_end_rental',
            'vehicle_role',
            'linked_vehicle',
            'in_stock',
            'purchase_date',
            'repair_order_name',
            'repair_schedule_date',
            'repair_service_type',
            'repair_vendor',
            'repair_odometer',
            'repair_estimation_end',
        ])->limit(5000)->get();
        
        // Filter Options Data
        $locations = Item::select('location')->distinct()->orderBy('location')->pluck('location');
        $roles = ['Main', 'Replacement']; // Hardcoded enum-like values
        $types = Item::whereNotNull('rental_type')->where('rental_type', '!=', '')->select('rental_type')->distinct()->pluck('rental_type');
        $years = Item::whereNotNull('year')->where('year', '!=', '')->select('year')->distinct()->orderByDesc('year')->pluck('year');

        return view('details', compact('items', 'category', 'sub', 'locations', 'roles', 'types', 'years'));
    }

    public function export(Request $request, InventoryService $inventory)
    {
        $category = $request->query('category');
        $sub = $request->query('sub');
        $searchQuery = $request->query('q'); 
        $format = $request->query('format', 'csv');
        
        $query = $this->buildFilterQuery($inventory, $category, $sub, $searchQuery);
        
        $timestamp = date('Y-m-d_H-i-s');
        $filename = "sdp_export_{$category}_{$timestamp}.{$format}";
        
        // Use Maatwebsite Excel
        $export = new \App\Exports\ItemsExport($query);
        
        if ($format === 'pdf') {
             return Excel::download($export, $filename, \Maatwebsite\Excel\Excel::DOMPDF);
        } elseif ($format === 'xlsx') {
             return Excel::download($export, $filename, \Maatwebsite\Excel\Excel::XLSX);
        } else {
             return Excel::download($export, $filename, \Maatwebsite\Excel\Excel::CSV);
        }
    }
    
    private function buildFilterQuery(InventoryService $inventory, $category, $sub, $searchQuery = null) {
        $query = Item::forUserBranch();
        $today = now()->format('Y-m-d');
        
        if ($category !== 'search') {
            $query->where('is_sold', false);
        }

        if ($category == 'search' && $searchQuery) {
            $query->where(function($q) use ($searchQuery) {
                $q->where('lot_number', 'like', "%$searchQuery%")
                  ->orWhere('product', 'like', "%$searchQuery%")
                  ->orWhere('current_customer', 'like', "%$searchQuery%")
                  ->orWhere('last_customer', 'like', "%$searchQuery%")
                  ->orWhere('location', 'like', "%$searchQuery%")
                  ->orWhere('internal_reference', 'like', "%$searchQuery%")
                  ->orWhere('sales_team', 'like', "%$searchQuery%");
            });
        } elseif ($category == 'active_rentals') {
            // Complex logic: "Active Rental"
            // 1. All Rented In Customer (Start <= Today)
            // 2. In Stock Original Without Replace (Count=1, Start <= Today)
            // 3. In Service (Ext+Int+Ins) Original Without Replace (Count=1, Start <= Today)
            
            $query->where(function($q) use ($today) {
                // 1. Customer Location
                $q->where(function($sub) use ($today) {
                    $sub->where('location', Location::RENTAL_CUSTOMER)
                        ->where(function($d) use ($today) {
                             $d->whereNull('actual_start_rental')
                               ->orWhere('actual_start_rental', '<=', $today);
                        });
                });
                
                // 2. In Stock Active (Original, Count 1)
                $q->orWhere(function($sub) use ($today) {
                    $sub->where('in_stock', true)
                        ->whereColumn('lot_number', 'reserved_lot')
                        ->whereNotNull('rental_id')
                        ->where('rental_id_count', 1)
                        ->where(function($d) use ($today) {
                             $d->whereNull('actual_start_rental')
                               ->orWhere('actual_start_rental', '<=', $today);
                        });
                });
                
                // 3. Service/Insurance Active (Original, Count 1)
                $q->orWhere(function($sub) use ($today) {
                    $sub->where(function($l) {
                            $l->where('location', 'like', Location::SERVICE_EXTERNAL . '%')
                              ->orWhere('location', Location::SERVICE_INTERNAL)
                              ->orWhere('location', 'like', Location::INSURANCE . '%');
                        })
                        ->whereColumn('lot_number', 'reserved_lot')
                        ->whereNotNull('rental_id')
                        ->where('rental_id_count', 1)
                        ->where(function($d) use ($today) {
                             $d->whereNull('actual_start_rental')
                               ->orWhere('actual_start_rental', '<=', $today);
                        });
                });
            });
            
        } elseif ($category == 'rented_original_customer') {
             // Explicit filter for "Original in Customer" (SDP Owned)
             $inventory->scopeRented($query);
             $query->whereColumn('lot_number', 'reserved_lot')
                   ->whereNotNull('reserved_lot')
                   ->where('reserved_lot', '!=', '')
                   ->where('is_vendor_rent', false);
        
        } elseif ($category == 'overdue_rentals') {
            // Vehicles still at customer location with rental end date today or past
            $query->where('location', Location::RENTAL_CUSTOMER)
                  ->whereNotNull('actual_end_rental')
                  ->whereDate('actual_end_rental', '<=', $today);
        } elseif ($category == 'vendor_rent') {
            $query->where('is_vendor_rent', true);
        } elseif ($category == 'in_stock') {
             if ($sub) {
                 if ($sub == 'Operation') $query->where('location', 'like', '%Operation%'); // Keep loose match or use constant?
                 elseif ($sub == 'in-Transit') $query->where('location', 'like', '%Transit%');
                 elseif ($sub == 'Jakarta') $query->where(function($q) { $q->where('location', 'like', '%JKT%')->orWhere('location', 'like', '%Jakarta%'); });
                 elseif ($sub == 'Surabaya') $query->where(function($q) { $q->where('location', 'like', '%SBY%')->orWhere('location', 'like', '%SUB%')->orWhere('location', 'like', '%Surabaya%'); });
                 elseif ($sub == 'Semarang') $query->where(function($q) { $q->where('location', 'like', '%SMG%')->orWhere('location', 'like', '%Semarang%'); });
                 elseif ($sub == 'Bandung') $query->where(function($q) { $q->where('location', 'like', '%BDG%')->orWhere('location', 'like', '%Bandung%'); });
                 elseif ($sub == 'Cirebon') $query->where(function($q) { $q->where('location', 'like', '%CRB%')->orWhere('location', 'like', '%CBN%')->orWhere('location', 'like', '%Cirebon%'); });
                 elseif ($sub == 'Cilegon') $query->where(function($q) { $q->where('location', 'like', '%CLG%')->orWhere('location', 'like', '%Cilegon%'); });
                 else $query->where('location', $sub);
             }
             $inventory->scopeInStock($query);
        } elseif ($category == 'stock_pure') {
            $inventory->scopeInStock($query)->where(function($q) {
                $q->whereNull('rental_id')->orWhere('rental_id', '');
            });
        } elseif ($category == 'stock_original') {
            $inventory->scopeInStock($query)->whereNotNull('rental_id')->where('rental_id', '!=', '')->where('actual_start_rental', '<=', $today);
            if ($sub == 'with_replace') $query->where('rental_id_count', '>', 1);
            if ($sub == 'no_replace') $query->where('rental_id_count', '<=', 1);
        } elseif ($category == 'stock_reserve') {
             $inventory->scopeInStock($query)->whereNotNull('rental_id')->where('rental_id', '!=', '')->where('actual_start_rental', '>', $today);
        } elseif ($category == 'rented') {
             $inventory->scopeRented($query);
             if ($sub == 'Vendor Rent') $query->where('is_vendor_rent', true);
             elseif ($sub == 'Original in Customer') $query->whereColumn('lot_number', 'reserved_lot')->whereNotNull('reserved_lot')->where('reserved_lot', '!=', '')->where('is_vendor_rent', false);
             elseif ($sub == 'Replacement') $query->whereNotNull('rental_id')->where('rental_id', '!=', '')->whereColumn('lot_number', '!=', 'reserved_lot')->where('is_vendor_rent', false);
             elseif ($sub == 'Replacement - Service') $query->whereNotNull('rental_id')->where('rental_id', '!=', '')->whereColumn('lot_number', '!=', 'reserved_lot')->where('is_vendor_rent', false)->where('product_movement_count', '>', 1);
             elseif ($sub == 'Replacement - RBO') $query->whereNotNull('rental_id')->where('rental_id', '!=', '')->whereColumn('lot_number', '!=', 'reserved_lot')->where('is_vendor_rent', false)->where('product_movement_count', '=', 1);
             elseif ($sub == 'Check Rent position') {
                  $query->where('location', Location::RENTAL_CUSTOMER)
                        ->where('is_vendor_rent', false)
                        ->where(function($q) {
                            $q->whereNull('rental_id')
                              ->orWhere('rental_id', '');
                        });
              }
        } elseif ($category == 'external_service' || $category == 'service_external') {
             $inventory->scopeExternalService($query);
              if ($sub) {
                if (str_contains($sub, 'Original') || $sub == 'original_no_replace') {
                     $query->whereColumn('lot_number', 'reserved_lot')->whereNotNull('rental_id')->where('rental_id', '!=', '');
                     if (str_contains($sub, 'with Replace')) $query->where('rental_id_count', '>', 1);
                     if (str_contains($sub, 'without Replace') || $sub == 'original_no_replace') $query->where('rental_id_count', 1);
                }
                if ($sub == 'Rented Replacement') $query->whereNotNull('rental_id')->where('rental_id', '!=', '')->whereColumn('lot_number', '!=', 'reserved_lot');
                if ($sub == 'Stock in Service') $query->where(function($q) { $q->whereNull('rental_id')->orWhere('rental_id', ''); });
              }
        } elseif ($category == 'internal_service' || $category == 'service_internal') {
             $inventory->scopeInternalService($query);
             if ($sub) {
                if (str_contains($sub, 'Original') || $sub == 'Original Rented without Replace') {
                    $query->whereColumn('lot_number', 'reserved_lot')->whereNotNull('rental_id')->where('rental_id', '!=', '');
                    if (str_contains($sub, 'with Replace')) $query->where('rental_id_count', '>', 1);
                    if (str_contains($sub, 'without Replace') || $sub == 'Original Rented without Replace') $query->where('rental_id_count', 1);
                }
                if ($sub == 'Rented Replacement') $query->whereNotNull('rental_id')->where('rental_id', '!=', '')->whereColumn('lot_number', '!=', 'reserved_lot');
                if ($sub == 'Stock in Internal Service') $query->where(function($q) { $q->whereNull('rental_id')->orWhere('rental_id', ''); });
             }
        } elseif ($category == 'insurance' || $category == 'service_insurance') {
             $inventory->scopeInsurance($query);
             if ($sub) {
                if (str_contains($sub, 'Original') || $sub == 'original_no_replace') {
                    $query->whereColumn('lot_number', 'reserved_lot')->whereNotNull('rental_id')->where('rental_id', '!=', '');
                    if (str_contains($sub, 'with Replace')) $query->where('rental_id_count', '>', 1);
                    if (str_contains($sub, 'without Replace') || $sub == 'original_no_replace') $query->where('rental_id_count', 1);
                }
                if ($sub == 'Rented Replacement') $query->whereNotNull('rental_id')->where('rental_id', '!=', '')->whereColumn('lot_number', '!=', 'reserved_lot'); 
                if ($sub == 'Stock in Insurance') $query->where(function($q) { $q->whereNull('rental_id')->orWhere('rental_id', ''); });
             }
        } elseif ($category == 'rental_type') {
             $query->where('is_active_rental', true);
             if ($sub) $query->where('rental_type', $sub);
             else $query->whereNotNull('rental_type')->where('rental_type', '!=', '');
        } elseif ($category == 'reserved_subscription') {
             $query->where('rental_type', 'Subscription')->where('actual_start_rental', '>', $today);
        } elseif ($category == 'inactive_subscription') {
             $query->where('rental_type', 'Subscription')->where('actual_end_rental', '<', $today);
        } elseif ($category == 'in_service') {
             $inventory->scopeInService($query);
        } elseif ($category == 'sdp_owned') {
             $inventory->scopeSdpOwned($query);
        } elseif ($category == 'uncategorized') {
             $query->where('in_stock', false)
                   ->where('location', '!=', Location::RENTAL_CUSTOMER)
                   ->where('location', 'not like', Location::SERVICE_EXTERNAL . '%')
                   ->where('location', '!=', Location::SERVICE_INTERNAL)
                   ->where('location', 'not like', Location::INSURANCE . '%');
        }
        
        return $query;
    }

    public function rentalPairs()
    {
        // Get all items not sold for the active branch scope (only columns rendered in rental_pairs view)
        $items = Item::forUserBranch()
            ->where('is_sold', false)
            ->whereNotNull('rental_id')
            ->where('rental_id', '!=', '')
            ->select([
                'id',
                'rental_id',
                'vehicle_role',
                'rental_type',
                'lot_number',
                'product',
                'internal_reference',
                'location',
                'purchase_date',
                'on_hand_quantity',
                'in_stock',
            ])
            ->get();
        // Group by rental_id
        $grouped = $items->groupBy('rental_id');
        
        $rentalPairs = [];
        foreach ($grouped as $rid => $group) {
            if ($group->count() > 1) {
                // Sort Main first
                $sorted = $group->sortBy(function($item) {
                     return $item->vehicle_role === 'Main' ? 0 : 1;
                });
                
                $main = $sorted->firstWhere('vehicle_role', 'Main');
                
                // Determine Category based on Main Unit Location
                $category = 'other';
                if ($main) {
                    $loc = $main->location;
                    if (stripos($loc, 'Service') !== false || stripos($loc, 'Insurance') !== false) {
                        $category = 'service';
                    } elseif ($main->in_stock) {
                        $category = 'stock';
                    } elseif ($loc === \App\Constants\Location::RENTAL_CUSTOMER) {
                        $category = 'customer';
                    }
                }

                $rentalPairs[$rid] = [
                    'rental_id' => $rid,
                    'vehicles' => $sorted->values(),
                    'main_vehicle' => $main,
                    'replacement_vehicles' => $sorted->where('vehicle_role', 'Replacement')->values(),
                    'category' => $category,
                ];
            }
        }
        
        $pairsCount = count($rentalPairs);
        
        // Count Stats
        $stats = [
            'total' => $pairsCount,
            'service' => collect($rentalPairs)->where('category', 'service')->count(),
            'stock' => collect($rentalPairs)->where('category', 'stock')->count(),
            'customer' => collect($rentalPairs)->where('category', 'customer')->count(),
            'other' => collect($rentalPairs)->where('category', 'other')->count(),
        ];
        
        // Metadata
        $latest = History::orderBy('snapshot_date', 'desc')->first();
        $metadata = ['imported_at' => $latest ? $latest->updated_at->format('Y-m-d H:i:s') : null];

        return view('rental_pairs', compact('rentalPairs', 'pairsCount', 'metadata', 'stats'));
    }
    public function totalStock()
    {
        // Get all unique values for filters
        $locations = Item::select('location')->distinct()->orderBy('location')->pluck('location');
        $products = Item::select('product')->distinct()->orderBy('product')->pluck('product');
        $types = Item::whereNotNull('rental_type')->where('rental_type', '!=', '')->select('rental_type')->distinct()->pluck('rental_type');
        
        return view('total_stock', compact('locations', 'products', 'types'));
    }

    public function filterTotalStock(Request $request, InventoryService $inventory)
    {
        $query = Item::forUserBranch()->where('is_sold', false)->where('on_hand_quantity', '>', 0);
        $filters = $request->input('filters', []);

        if (!empty($filters)) {
            $inventory->applyAdvancedFilters($query, $filters);
        }

        // Apply sorting (allowlisted columns only)
        $sortCol = InventoryService::sanitizeSortColumn($request->input('sortCol', 'id'), 'id');
        $sortAsc = filter_var($request->input('sortAsc', true), FILTER_VALIDATE_BOOLEAN);
        $direction = $sortAsc ? 'asc' : 'desc';
        $query->orderBy($sortCol, $direction);

        // Pagination (select only rendered/sorted columns so sensitive fields stay out of JSON payload)
        $perPage = max(1, min(500, (int) $request->input('perPage', 50)));
        $items = $query->select([
            'id',
            'lot_number',
            'product',
            'internal_reference',
            'engine_number',
            'location',
            'on_hand_quantity',
            'rental_type',
            'is_vendor_rent',
            'current_customer',
            'warehouse',
            'rental_id',
            'rental_id_count',
            'contract_ref',
            'actual_start_rental',
            'actual_end_rental',
            'vehicle_role',
            'linked_vehicle',
            'in_stock',
            'purchase_date',
            'repair_order_name',
            'repair_schedule_date',
            'repair_service_type',
            'repair_vendor',
            'repair_odometer',
            'repair_estimation_end',
        ])->paginate($perPage);

        return response()->json($items);
    }

    public function exportTotalStock(Request $request)
    {
        $filters = $request->input('filters', []);
        
        // When sent via form.submit(), JSON might be a string
        if (is_string($filters)) {
            $filters = json_decode($filters, true) ?? [];
        }
        
        // Handle sorting from request (allowlisted columns only)
        $sortCol = InventoryService::sanitizeSortColumn($request->input('sortCol', 'lot_number'), 'lot_number');
        $sortAsc = filter_var($request->input('sortAsc', true), FILTER_VALIDATE_BOOLEAN);
        
        $filename = 'total_stock_' . now()->format('Ymd_His') . '.xlsx';
        
        return Excel::download(
            new \App\Exports\TotalStockExport($filters, $sortCol, $sortAsc), 
            $filename
        );
    }

    /**
     * Fetch repair history for a lot number from Odoo (live API call).
     */
    public function repairHistory(string $lotNumber)
    {
        if (!Item::forUserBranch()->where('lot_number', $lotNumber)->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized: Vehicle does not belong to your active branch scope.',
                'data' => [],
            ], 403);
        }

        try {
            $odoo = new \App\Services\OdooService();
            $result = $odoo->fetchRepairHistory($lotNumber);
            
            return response()->json($result);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch repair history: ' . $e->getMessage(),
                'data' => [],
            ]);
        }
    }

    /**
     * Fetch traceability report for a lot number from Odoo (live API call).
     */
    public function traceabilityReport(string $lotNumber)
    {
        if (!Item::forUserBranch()->where('lot_number', $lotNumber)->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized: Vehicle does not belong to your active branch scope.',
                'data' => [],
            ], 403);
        }

        try {
            $odoo = new \App\Services\OdooService();
            $result = $odoo->fetchTraceabilityReport($lotNumber);
            
            return response()->json($result);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch traceability report: ' . $e->getMessage(),
                'data' => [],
            ]);
        }
    }

    /**
     * Page: Active Rentals grouped by Customer with lot serial count.
     */
    public function activeRentalsByCustomer()
    {
        $result = $this->buildActiveRentalsByCustomerData();

        $totalCustomers = $result->count();
        $totalLots = $result->sum('lot_count');

        return view('active_rentals_by_customer', compact('result', 'totalCustomers', 'totalLots'));
    }

    /**
     * Export: Active Rentals grouped by Customer.
     */
    public function exportActiveRentalsByCustomer(Request $request)
    {
        $result = $this->buildActiveRentalsByCustomerData();
        $format = $request->query('format', 'xlsx');
        $timestamp = date('Y-m-d_H-i-s');
        $filename = "active_rentals_by_customer_{$timestamp}.{$format}";

        $export = new \App\Exports\ActiveRentalByCustomerExport($result->toArray());

        if ($format === 'csv') {
            return Excel::download($export, $filename, \Maatwebsite\Excel\Excel::CSV);
        }
        return Excel::download($export, $filename, \Maatwebsite\Excel\Excel::XLSX);
    }

    /**
     * Shared: Build active rentals grouped by customer data.
     */
    private function buildActiveRentalsByCustomerData()
    {
        $today = now()->format('Y-m-d');

        $items = Item::forUserBranch()->where('is_sold', false)
            ->where(function($q) use ($today) {
                // 1. Customer Location
                $q->where(function($sub) use ($today) {
                    $sub->where('location', Location::RENTAL_CUSTOMER)
                        ->where(function($d) use ($today) {
                            $d->whereNull('actual_start_rental')
                              ->orWhere('actual_start_rental', '<=', $today);
                        });
                });

                // 2. In Stock Active (Original, Count 1)
                $q->orWhere(function($sub) use ($today) {
                    $sub->where('in_stock', true)
                        ->whereColumn('lot_number', 'reserved_lot')
                        ->whereNotNull('rental_id')
                        ->where('rental_id_count', 1)
                        ->where(function($d) use ($today) {
                            $d->whereNull('actual_start_rental')
                              ->orWhere('actual_start_rental', '<=', $today);
                        });
                });

                // 3. Service/Insurance Active (Original, Count 1)
                $q->orWhere(function($sub) use ($today) {
                    $sub->where(function($l) {
                            $l->where('location', 'like', Location::SERVICE_EXTERNAL . '%')
                              ->orWhere('location', Location::SERVICE_INTERNAL)
                              ->orWhere('location', 'like', Location::INSURANCE . '%');
                        })
                        ->whereColumn('lot_number', 'reserved_lot')
                        ->whereNotNull('rental_id')
                        ->where('rental_id_count', 1)
                        ->where(function($d) use ($today) {
                            $d->whereNull('actual_start_rental')
                              ->orWhere('actual_start_rental', '<=', $today);
                        });
                });
            })
            ->get(['lot_number', 'product', 'current_customer', 'location', 'rental_type', 'rental_id']);

        $grouped = $items->groupBy(fn($item) => $item->current_customer ?: 'Unknown');

        return $grouped->map(fn($group, $customer) => [
            'customer' => $customer,
            'lot_count' => $group->count(),
            'lots' => $group->map(fn($i) => [
                'lot_number' => $i->lot_number,
                'product' => $i->product,
                'location' => $i->location,
                'rental_type' => $i->rental_type,
            ])->values()->toArray(),
        ])->sortByDesc('lot_count')->values();
    }
    /**
     * Fetch movement history for a specific location from Odoo.
     */
    public function apiLocationHistory(Request $request)
    {
        $location = $request->query('location');
        if (!$location) {
            return response()->json(['success' => false, 'message' => 'Location name is required.']);
        }

        try {
            $odoo = new \App\Services\OdooService();
            $result = $odoo->fetchLocationHistory($location);
            return response()->json($result);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch location history: ' . $e->getMessage()
            ]);
        }
    }

    /**
     * Fetch search suggestions (lot_number, product, and customer) based on query.
     */
    public function suggestions(Request $request)
    {
        $q = trim($request->query('q', ''));
        if (!$q || strlen($q) < 2) {
            return response()->json([]);
        }

        $results = [];

        // 1. Fetch matching Customers
        $customerMatches = Item::forUserBranch()
            ->whereNotNull('current_customer')
            ->where('current_customer', '!=', '')
            ->where('current_customer', 'like', "%$q%")
            ->select('current_customer', \Illuminate\Support\Facades\DB::raw('count(*) as unit_count'))
            ->groupBy('current_customer')
            ->orderByDesc('unit_count')
            ->limit(5)
            ->get();

        foreach ($customerMatches as $cust) {
            $results[] = [
                'type' => 'customer',
                'title' => $cust->current_customer,
                'subtitle' => 'Customer • ' . $cust->unit_count . ' ' . ($cust->unit_count === 1 ? 'unit' : 'units'),
                'value' => $cust->current_customer,
                'lot_number' => $cust->current_customer, // fallback
                'product' => 'Customer (' . $cust->unit_count . ' units)', // fallback
            ];
        }

        // 2. Fetch matching Vehicles (lot_number, product)
        $vehicleLimit = count($results) > 0 ? (12 - count($results)) : 10;
        $vehicleMatches = Item::forUserBranch()
            ->where(function($query) use ($q) {
                $query->where('lot_number', 'like', "%$q%")
                      ->orWhere('product', 'like', "%$q%");
            })
            ->select('lot_number', 'product', 'current_customer')
            ->distinct()
            ->limit($vehicleLimit)
            ->get();

        foreach ($vehicleMatches as $veh) {
            $subtitle = $veh->product;
            if (!empty($veh->current_customer)) {
                $subtitle .= ' • ' . $veh->current_customer;
            }

            $results[] = [
                'type' => 'vehicle',
                'title' => $veh->lot_number,
                'subtitle' => $subtitle,
                'value' => $veh->lot_number,
                'lot_number' => $veh->lot_number,
                'product' => $veh->product,
            ];
        }

        return response()->json($results);
    }

    /**
     * Display Stock Nasional Report (Laporan Harian Jumlah Mobil - Nationwide)
     */
    public function stockNasional(Request $request)
    {
        $user = auth()->user();
        if (!$user || !$user->canViewStockNasional()) {
            abort(403, 'Access Denied: You do not have permission to view Stock Nasional.');
        }

        $forceRefresh = $request->boolean('refresh');
        $odooService = app(\App\Services\OdooService::class);
        $report = $odooService->fetchStockNasionalReport($forceRefresh);

        return view('dashboard.stock_nasional', [
            'report' => $report,
        ]);
    }

    /**
     * Export Stock Nasional Report as Excel (.xlsx)
     */
    public function exportStockNasionalExcel(Request $request)
    {
        $user = auth()->user();
        if (!$user || !$user->canViewStockNasional()) {
            abort(403, 'Access Denied: You do not have permission to export Stock Nasional.');
        }

        $odooService = app(\App\Services\OdooService::class);
        $report = $odooService->fetchStockNasionalReport($request->boolean('refresh'));

        $filename = 'Stock_Nasional_' . date('Y-m-d') . '.xlsx';
        return Excel::download(new \App\Exports\StockNasionalExport($report), $filename);
    }

    /**
     * Export Stock Nasional Report as PDF (.pdf)
     */
    public function exportStockNasionalPdf(Request $request)
    {
        $user = auth()->user();
        if (!$user || !$user->canViewStockNasional()) {
            abort(403, 'Access Denied: You do not have permission to export Stock Nasional.');
        }

        $odooService = app(\App\Services\OdooService::class);
        $report = $odooService->fetchStockNasionalReport($request->boolean('refresh'));

        $options = new \Dompdf\Options();
        $options->set('isHtml5ParserEnabled', true);
        $options->set('isRemoteEnabled', true);

        $dompdf = new \Dompdf\Dompdf($options);
        $html = view('exports.stock_nasional_pdf', ['report' => $report])->render();
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $filename = 'Stock_Nasional_' . date('Y-m-d') . '.pdf';
        return response()->streamDownload(
            fn () => print($dompdf->output()),
            $filename,
            ['Content-Type' => 'application/pdf']
        );
    }
}

