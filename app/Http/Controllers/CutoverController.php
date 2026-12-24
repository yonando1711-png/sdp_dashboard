<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Models\User;
use App\Support\CutoverControl;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CutoverController extends Controller
{
    public function index()
    {
        return view('admin.cutover.index', [
            'maintenanceMode' => CutoverControl::isMaintenanceMode(),
            'maintenanceMessage' => CutoverControl::maintenanceMessage(),
            'syncFrozen' => CutoverControl::isSyncFrozen(),
            'redirectEnabled' => CutoverControl::isRedirectEnabled(),
            'redirectUrl' => CutoverControl::redirectUrl(),
            'syncInfo' => CutoverControl::syncLockInfo(),
            'autoSkEnabled' => Setting::getValue('surat_kuasa_auto_enabled', 'false') === 'true',
            'adminBypassUrl' => route('login') . '?admin=1',
        ]);
    }

    public function toggle(Request $request)
    {
        $validated = $request->validate([
            'feature' => 'required|in:maintenance_mode,sync_frozen,redirect_enabled',
            'enabled' => 'required|in:0,1',
        ]);

        $feature = $validated['feature'];
        $enable = $validated['enabled'] === '1';

        if ($feature === 'maintenance_mode') {
            CutoverControl::set(CutoverControl::KEY_MAINTENANCE_MODE, $enable ? '1' : '0');
            if ($enable) {
                $this->terminateNonAdminDbSessions();
                return back()->with('success', 'Maintenance Mode AKTIF — seluruh user non-IT-Admin dikeluarkan dan halaman publik menampilkan APP UNDER MAINTENANCE.');
            }
            return back()->with('success', 'Maintenance Mode NONAKTIF — semua user dapat login kembali.');
        }

        if ($feature === 'sync_frozen') {
            CutoverControl::set(CutoverControl::KEY_SYNC_FROZEN, $enable ? '1' : '0');
            if ($enable) {
                // Double protection: also disable scheduled Odoo sync AND Auto Surat Kuasa email
                Setting::set('odoo_schedule_enabled', 'false');
                Setting::set('surat_kuasa_auto_enabled', 'false');
                $info = CutoverControl::syncLockInfo();
                if ($info['running']) {
                    return back()->with('error', 'Sync Freeze AKTIF — tidak ada sync / Auto SK baru yang akan berjalan, namun 1 sync masih berlangsung. Tunggu status berubah menjadi AMAN UNTUK BACKUP sebelum backup.');
                }
                return back()->with('success', 'Sync Freeze & Auto SK Freeze AKTIF & 0 sync sedang berjalan — AMAN UNTUK BACKUP sekarang!');
            }
            return back()->with('success', 'Sync Freeze NONAKTIF — sinkronisasi manual dapat dijalankan kembali (aktifkan kembali Auto-Sync / Auto SK di Settings jika diperlukan).');
        }

        if ($feature === 'redirect_enabled') {
            if ($enable) {
                $url = trim((string) $request->input('redirect_url', CutoverControl::redirectUrl()));
                if ($url !== '') {
                    CutoverControl::set(CutoverControl::KEY_REDIRECT_URL, $url);
                }
                if (!CutoverControl::isValidRedirectUrl(CutoverControl::redirectUrl())) {
                    return back()->with('error', 'Masukkan URL tujuan HARENT Portal yang valid (diawali https:// atau http://) sebelum menyalakan Auto-Redirect.');
                }
                CutoverControl::set(CutoverControl::KEY_REDIRECT_ENABLED, '1');
                $this->terminateNonAdminDbSessions();
                return back()->with('success', 'Auto-Redirect AKTIF menuju ' . CutoverControl::redirectUrl() . '. Login IT Admin tetap bisa melalui /login?admin=1.');
            }
            CutoverControl::set(CutoverControl::KEY_REDIRECT_ENABLED, '0');
            return back()->with('success', 'Auto-Redirect NONAKTIF.');
        }

        return back();
    }

    public function updateSettings(Request $request)
    {
        $validated = $request->validate([
            'maintenance_message' => 'nullable|string|max:500',
            'redirect_url' => 'nullable|url:http,https|max:500',
        ]);

        CutoverControl::set(
            CutoverControl::KEY_MAINTENANCE_MESSAGE,
            trim((string) ($validated['maintenance_message'] ?? '')) ?: CutoverControl::DEFAULT_MAINTENANCE_MESSAGE
        );

        $redirectUrl = trim((string) ($validated['redirect_url'] ?? ''));
        CutoverControl::set(CutoverControl::KEY_REDIRECT_URL, $redirectUrl);

        if ($redirectUrl === '' && CutoverControl::isRedirectToggleRawOn()) {
            CutoverControl::set(CutoverControl::KEY_REDIRECT_ENABLED, '0');
        }

        return back()->with('success', 'Pesan Maintenance & URL Redirect HARENT Portal berhasil disimpan.');
    }

    public function status()
    {
        return response()->json([
            'maintenance_mode' => CutoverControl::isMaintenanceMode(),
            'sync_frozen' => CutoverControl::isSyncFrozen(),
            'redirect_enabled' => CutoverControl::isRedirectEnabled(),
            'sync' => CutoverControl::syncLockInfo(),
        ]);
    }

    private function terminateNonAdminDbSessions(): void
    {
        try {
            if (Schema::hasTable('sessions')) {
                $nonAdminIds = User::where('role', '!=', 'it_admin')->pluck('id')->all();
                if (!empty($nonAdminIds)) {
                    DB::table('sessions')->whereIn('user_id', $nonAdminIds)->delete();
                }
            }
        } catch (\Throwable $e) {
            // File session driver — EnforceCutoverControls logs out non-admins cleanly on next request
        }
    }
}
