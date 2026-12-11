<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'branch',
        'role',
        'menu_permissions',
        'can_view_stock_nasional',
        'can_view_lor_smd',
        'can_view_smd_last_invoice_date',
        'can_export_lor_smd',
        'can_view_et_report',
        'can_view_cadangan_biaya',
        'can_view_lor_list_so',
        'can_export_disposal',
        'can_view_accounting_report',
        'can_view_summary_rented_vehicle',
        'can_view_uninvoiced_accounting',
        'can_view_uncovered_cost',
        'allowed_salespersons',
        'allowed_sales_teams',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'menu_permissions' => 'array',
            'can_view_stock_nasional' => 'boolean',
            'can_view_lor_smd' => 'boolean',
            'can_view_smd_last_invoice_date' => 'boolean',
            'can_export_lor_smd' => 'boolean',
            'can_view_et_report' => 'boolean',
            'can_view_cadangan_biaya' => 'boolean',
            'can_view_lor_list_so' => 'boolean',
            'can_export_disposal' => 'boolean',
            'can_view_accounting_report' => 'boolean',
            'can_view_summary_rented_vehicle' => 'boolean',
            'can_view_uninvoiced_accounting' => 'boolean',
            'can_view_uncovered_cost' => 'boolean',
            'allowed_salespersons' => 'array',
            'allowed_sales_teams' => 'array',
        ];
    }

    /**
     * Check if user is IT Admin
     */
    public function isItAdmin(): bool
    {
        return $this->role === 'it_admin';
    }

    /**
     * Check if user can view Stock Nasional under Dashboard
     */
    public function canViewStockNasional(): bool
    {
        return $this->isItAdmin() || (bool) $this->can_view_stock_nasional;
    }

    /**
     * Check if user can access LoR (SMD)
     */
    public function canAccessSmd(): bool
    {
        return $this->isItAdmin() || (bool) $this->can_view_lor_smd;
    }

    /**
     * Check if user can view Last Invoice Date on LoR (SMD)
     */
    public function canViewSmdLastInvoiceDate(): bool
    {
        return $this->isItAdmin() || ($this->canAccessSmd() && (bool) $this->can_view_smd_last_invoice_date);
    }

    /**
     * Check if user can export data on LoR (SMD)
     */
    public function canExportSmd(): bool
    {
        return $this->isItAdmin() || ($this->canAccessSmd() && (bool) $this->can_export_lor_smd);
    }

    /**
     * Check if user can view ET Report under LoR (SMD)
     */
    public function canViewEtReport(): bool
    {
        return $this->isItAdmin() || ($this->canAccessSmd() && (bool) $this->can_view_et_report);
    }

    /**
     * Check if user can view Cadangan Biaya Report under LoR (SMD)
     */
    public function canViewCadanganBiaya(): bool
    {
        return $this->isItAdmin() || ($this->canAccessSmd() && (bool) $this->can_view_cadangan_biaya);
    }

    /**
     * Check if user can view List SO Report under LoR (SMD)
     */
    public function canViewListSo(): bool
    {
        return $this->isItAdmin() || ($this->canAccessSmd() && (bool) $this->can_view_lor_list_so);
    }

    /**
     * Check if user can export data on Disposal
     */
    public function canExportDisposal(): bool
    {
        return $this->isItAdmin() || ($this->hasMenuPermission('disposal') && (bool) $this->can_export_disposal);
    }

    /**
     * Check if user can access Accounting Report menu
     */
    public function canAccessAccountingReport(): bool
    {
        return $this->isItAdmin() || (bool) $this->can_view_accounting_report;
    }

    /**
     * Check if user can view Summary Rented Vehicle under Accounting Report
     */
    public function canViewSummaryRentedVehicle(): bool
    {
        return $this->isItAdmin() || ($this->canAccessAccountingReport() && (bool) $this->can_view_summary_rented_vehicle);
    }

    /**
     * Check if user can view Uninvoiced Accounting under Accounting Report
     */
    public function canViewUninvoicedAccounting(): bool
    {
        return $this->isItAdmin() || ($this->canAccessAccountingReport() && (bool) $this->can_view_uninvoiced_accounting);
    }

    public function canViewUncoveredCost(): bool
    {
        return $this->isItAdmin() || ($this->canAccessAccountingReport() && (bool) $this->can_view_uncovered_cost);
    }

    /**
     * Get allowed salespersons array
     */
    public function getAllowedSalespersons(): array
    {
        return is_array($this->allowed_salespersons) ? array_values(array_filter($this->allowed_salespersons)) : [];
    }

    /**
     * Get allowed sales teams array
     */
    public function getAllowedSalesTeams(): array
    {
        return is_array($this->allowed_sales_teams) ? array_values(array_filter($this->allowed_sales_teams)) : [];
    }

    /**
     * Check if user is Jakarta branch or IT Admin (nationwide view)
     */
    public function isNationwide(): bool
    {
        return $this->isItAdmin() || strtoupper((string) $this->branch) === 'ALL' || strtoupper((string) $this->branch) === 'JKT' || strtoupper((string) $this->branch) === 'JAKARTA';
    }

    /**
     * Check if user has permission for a specific menu
     */
    public function hasMenuPermission(string $menu): bool
    {
        if ($this->isItAdmin()) {
            return true;
        }

        // Standardize key hyphens/underscores
        $key = str_replace('_', '-', strtolower($menu));

        if ($key === 'stock-nasional' || $key === 'dashboard-stock-nasional') {
            return $this->canViewStockNasional();
        }

        if ($key === 'lor-smd') {
            return $this->canAccessSmd();
        }

        if ($key === 'et-report' || $key === 'lor-et-report') {
            return $this->canViewEtReport();
        }

        if ($key === 'cadangan-biaya' || $key === 'lor-cadangan-biaya') {
            return $this->canViewCadanganBiaya();
        }

        if ($key === 'list-so' || $key === 'lor-list-so') {
            return $this->canViewListSo();
        }

        if ($key === 'accounting-report' || $key === 'accounting') {
            return $this->canAccessAccountingReport();
        }

        if ($key === 'summary-rented-vehicle' || $key === 'accounting-summary-rented') {
            return $this->canViewSummaryRentedVehicle();
        }

        if ($key === 'uninvoiced-accounting' || $key === 'accounting-uninvoiced' || $key === 'uninvoiced') {
            return $this->canViewUninvoicedAccounting();
        }
        if ($key === 'uncovered-cost' || $key === 'accounting-uncovered-cost') {
            return $this->canViewUncoveredCost();
        }

        // If custom menu_permissions array exists for this account, strictly enforce it!
        if (is_array($this->menu_permissions)) {
            return in_array($menu, $this->menu_permissions)
                || in_array($key, $this->menu_permissions)
                || ($key === 'inventory' && (in_array('in-stock', $this->menu_permissions) || in_array('active-rentals', $this->menu_permissions) || in_array('in-service', $this->menu_permissions)))
                || ($key === 'active-rentals' && (in_array('active-rental', $this->menu_permissions) || in_array('active-rentals', $this->menu_permissions)))
                || ($key === 'in-stock' && (in_array('in_stock', $this->menu_permissions) || in_array('in-stock', $this->menu_permissions)))
                || ($key === 'in-service' && (in_array('in_service', $this->menu_permissions) || in_array('in-service', $this->menu_permissions)));
        }

        // Default fallbacks when menu_permissions is null (Unconfigured accounts)
        // Non-Jakarta/Non-Nationwide branches default to basic stock menus only (no LoR, CRM, Surat Kuasa, or Disposal unless explicitly permitted above)
        if ($this->isNationwide()) {
            return in_array($key, ['dashboard', 'total-stock', 'rental-pairs', 'in-stock', 'active-rentals', 'in-service', 'inventory', 'details', 'lor', 'crm', 'surat-kuasa', 'disposal']);
        }

        return in_array($key, ['dashboard', 'total-stock', 'rental-pairs', 'in-stock', 'active-rentals', 'in-service', 'inventory', 'details']);
    }

    /**
     * Get effective menu permissions array (used for initializing edit forms)
     */
    public function getEffectiveMenuPermissions(): array
    {
        if (is_array($this->menu_permissions)) {
            return array_values(array_filter($this->menu_permissions));
        }

        if ($this->isNationwide()) {
            return ['dashboard', 'total-stock', 'rental-pairs', 'in-stock', 'active-rentals', 'in-service', 'lor', 'crm', 'surat-kuasa', 'disposal'];
        }

        return ['dashboard', 'total-stock', 'rental-pairs', 'in-stock', 'active-rentals', 'in-service'];
    }

    /**
     * Get array of matching warehouse names for this user's branch query scope
     */
    public function getBranchWarehouses(?string $branchCode = null): ?array
    {
        $branch = strtoupper(trim((string) ($branchCode ?? $this->branch)));

        if ($branch === 'ALL') {
            return null; // Null means no filtering (all nationwide data)
        }

        $map = [
            'JKT' => ['JAKARTA'],
            'JAKARTA' => ['JAKARTA'],
            'SUB' => ['SURABAYA'],
            'SURABAYA' => ['SURABAYA'],
            'SMG' => ['SEMARANG'],
            'SEMARANG' => ['SEMARANG'],
            'DPS' => ['DENPASAR', 'BALI'],
            'BALI' => ['DENPASAR', 'BALI'],
            'DENPASAR' => ['DENPASAR', 'BALI'],
            'BDG' => ['BANDUNG'],
            'BANDUNG' => ['BANDUNG'],
            'CLG' => ['CILEGON'],
            'CILEGON' => ['CILEGON'],
            'CRB' => ['CIREBON'],
            'CIREBON' => ['CIREBON'],
            'MKS' => ['MAKASAR'],
            'MAKASAR' => ['MAKASAR'],
            'PLM' => ['PALEMBANG'],
            'PALEMBANG' => ['PALEMBANG'],
            'MDN' => ['MEDAN'],
            'MEDAN' => ['MEDAN'],
        ];

        return $map[$branch] ?? [$branch];
    }

    /**
     * Get physical location prefixes for a branch (e.g. SDSUB for Surabaya, SDJKT for Jakarta)
     */
    public function getBranchLocationPrefixes(?string $branchCode = null): ?array
    {
        $branch = strtoupper(trim((string) ($branchCode ?? $this->branch)));

        if ($branch === 'ALL') {
            return null;
        }

        $prefixMap = [
            'JKT' => ['SDJKT', 'JAKARTA'],
            'JAKARTA' => ['SDJKT', 'JAKARTA'],
            'SUB' => ['SDSUB', 'SURABAYA'],
            'SURABAYA' => ['SDSUB', 'SURABAYA'],
            'SMG' => ['SDSMG', 'SEMARANG'],
            'SEMARANG' => ['SDSMG', 'SEMARANG'],
            'DPS' => ['SDDPS', 'BALI', 'DENPASAR'],
            'BALI' => ['SDDPS', 'BALI', 'DENPASAR'],
            'DENPASAR' => ['SDDPS', 'BALI', 'DENPASAR'],
            'BDG' => ['SDBDG', 'BANDUNG'],
            'BANDUNG' => ['SDBDG', 'BANDUNG'],
            'CLG' => ['SDCLG', 'CILEGON'],
            'CILEGON' => ['SDCLG', 'CILEGON'],
            'CRB' => ['SDCRB', 'CIREBON'],
            'CIREBON' => ['SDCRB', 'CIREBON'],
            'MKS' => ['SDMKS', 'MAKASAR'],
            'MAKASAR' => ['SDMKS', 'MAKASAR'],
            'PLM' => ['SDPLM', 'PALEMBANG'],
            'PALEMBANG' => ['SDPLM', 'PALEMBANG'],
            'MDN' => ['SDMDN', 'MEDAN'],
            'MEDAN' => ['SDMDN', 'MEDAN'],
            'LMP' => ['SDLMP', 'LAMPUNG'],
            'LAMPUNG' => ['SDLMP', 'LAMPUNG'],
            'PKN' => ['SDPKN', 'PEKANBARU'],
            'PEKANBARU' => ['SDPKN', 'PEKANBARU'],
            'YOG' => ['SDYOG', 'YOGYAKARTA'],
            'YOGYAKARTA' => ['SDYOG', 'YOGYAKARTA'],
            'PML' => ['SDPML', 'POMALA'],
            'POMALA' => ['SDPML', 'POMALA'],
        ];

        return $prefixMap[$branch] ?? [$branch];
    }
}
