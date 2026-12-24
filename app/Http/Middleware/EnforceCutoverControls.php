<?php

namespace App\Http\Middleware;

use App\Support\CutoverControl;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnforceCutoverControls
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('up')) {
            return $next($request);
        }

        // 0. Block all manual Odoo/UC/SK sync POST endpoints when Sync Freeze is ON
        if (CutoverControl::isSyncFrozen() && $request->isMethod('post') && $this->isManualSyncRequest($request)) {
            $msg = 'Sinkronisasi sedang dibekukan (Cutover Sync Freeze AKTIF). Nonaktifkan Sync Freeze di menu Migration / Cutover untuk menjalankan sync.';
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'frozen' => true,
                    'message' => $msg,
                ], 423);
            }
            return back()->with('error', $msg);
        }

        $redirectOn = CutoverControl::isRedirectEnabled();
        $redirectUrl = $redirectOn ? CutoverControl::redirectUrl() : '';
        $maintenanceOn = CutoverControl::isMaintenanceMode();

        if (!$redirectOn && !$maintenanceOn) {
            return $next($request);
        }

        // 1. Authenticated user check
        if (Auth::check()) {
            $user = Auth::user();
            if ($user && $user->isItAdmin()) {
                return $next($request);
            }

            // Safely log out non-IT-Admin user immediately
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'maintenance' => true,
                    'redirect_url' => $redirectOn ? $redirectUrl : route('login'),
                    'message' => $redirectOn
                        ? 'Aplikasi telah dipindahkan ke HARENT Portal.'
                        : CutoverControl::maintenanceMessage(),
                ], 503);
            }

            if ($redirectOn) {
                return redirect()->away($redirectUrl);
            }

            return response()->view('errors.cutover-maintenance', [
                'message' => CutoverControl::maintenanceMessage(),
            ], 503);
        }

        // 2. Guest user check — IT Admin anti-lockout login via /login?admin=1
        $isAdminBypassQuery = $request->is('login') && $request->isMethod('get') && $request->query('admin') === '1';
        if ($isAdminBypassQuery) {
            $request->session()->put('cutover_admin_bypass', true);
            return $next($request);
        }

        $isAdminLoginPost = $request->is('login') && $request->isMethod('post')
            && ($request->session()->get('cutover_admin_bypass') === true || $request->boolean('admin_bypass'));

        $isAdminLoginRetry = $request->is('login') && $request->isMethod('get')
            && $request->session()->get('cutover_admin_bypass') === true
            && $request->session()->has('errors');

        if ($isAdminLoginPost || $isAdminLoginRetry) {
            return $next($request);
        }

        if ($redirectOn) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'redirect_url' => $redirectUrl,
                    'message' => 'Aplikasi telah dipindahkan ke HARENT Portal.',
                ], 503);
            }
            return redirect()->away($redirectUrl);
        }

        if ($maintenanceOn) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'maintenance' => true,
                    'message' => CutoverControl::maintenanceMessage(),
                ], 503);
            }
            return response()->view('errors.cutover-maintenance', [
                'message' => CutoverControl::maintenanceMessage(),
            ], 503);
        }

        return $next($request);
    }

    private function isManualSyncRequest(Request $request): bool
    {
        $path = trim($request->path(), '/');
        if (str_starts_with($path, 'settings/cutover')) {
            return false;
        }
        return (bool) preg_match(
            '#^(import/odoo/sync|surat-kuasa/(?:sync-odoo|fast-sync)|disposal/sync|lor/smd/list-so/sync|accounting/(?:summary-rented-vehicle|uninvoiced)/sync|uncovered-cost/sync(?:/.*)?)$#i',
            $path
        );
    }
}
