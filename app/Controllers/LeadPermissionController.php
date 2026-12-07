<?php
namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Models\User;
use App\Models\UserLeadPermission;
use App\Services\LeadAuditService;
use Exception;

class LeadPermissionController {

    private function requireAdmin(): ?\App\Models\User {
        $user = Auth::user();
        if (!$user || $user->role !== 'admin') {
            flash('error', 'Administrator privileges are required.');
            redirect('/dashboard');
            return null;
        }
        return $user;
    }

    private function resolveId(Request $request, int|string|array $id): int {
        if (is_array($id)) {
            return (int)($id['id'] ?? $request->input('id', 0));
        }
        return (int)($id ?: $request->input('id', 0));
    }

    public function show(Request $request, int|string|array $id = 0): string {
        $admin = $this->requireAdmin();
        if (!$admin) {
            return '';
        }

        $userId = $this->resolveId($request, $id);
        $targetUser = User::find($userId);

        if (!$targetUser) {
            flash('error', 'User not found.');
            redirect('/admin/users');
            return '';
        }

        $allKeys = array_keys(UserLeadPermission::PERMISSIONS);
        $userPerms = $targetUser->getLeadPermissions();
        $presets = UserLeadPermission::PRESETS;

        return View::render('admin/users/permissions', [
            'admin' => $admin,
            'targetUser' => $targetUser,
            'allKeys' => $allKeys,
            'userPerms' => $userPerms,
            'presets' => $presets,
        ]);
    }

    public function update(Request $request, int|string|array $id = 0): void {
        $admin = $this->requireAdmin();
        if (!$admin) {
            return;
        }

        $userId = $this->resolveId($request, $id);
        $targetUser = User::find($userId);

        if (!$targetUser) {
            flash('error', 'User not found.');
            redirect('/admin/users');
            return;
        }

        $submitted = (array)$request->input('permissions', []);
        $beforePerms = $targetUser->getLeadPermissions();

        // Build boolean map for all known keys and persist each permission
        $newPerms = [];
        foreach (array_keys(UserLeadPermission::PERMISSIONS) as $key) {
            $granted = !empty($submitted[$key]);
            $newPerms[$key] = $granted;
            UserLeadPermission::setPermission($targetUser->id, $key, $granted, $admin->id);
        }

        LeadAuditService::log(
            userId: $admin->id,
            action: 'lead_permission.update',
            entityType: 'user',
            entityId: $targetUser->id,
            beforeState: $beforePerms,
            afterState: $newPerms,
            metadata: ['target_user_email' => $targetUser->email],
            ipAddress: $request->server('REMOTE_ADDR'),
            userAgent: $request->server('HTTP_USER_AGENT')
        );

        flash('success', "Lead permissions updated for {$targetUser->name} ({$targetUser->email}).");
        redirect("/admin/users/{$targetUser->id}/permissions");
    }

    public function applyPreset(Request $request, int|string|array $id = 0): void {
        $admin = $this->requireAdmin();
        if (!$admin) {
            return;
        }

        $userId = $this->resolveId($request, $id);
        $targetUser = User::find($userId);

        if (!$targetUser) {
            flash('error', 'User not found.');
            redirect('/admin/users');
            return;
        }

        $preset = trim((string)$request->input('preset', ''));
        if (!isset(UserLeadPermission::PRESETS[$preset])) {
            flash('error', "Invalid permission preset '{$preset}'.");
            redirect("/admin/users/{$targetUser->id}/permissions");
            return;
        }

        $beforePerms = $targetUser->getLeadPermissions();
        $targetUser->applyLeadRolePreset($preset, $admin->id);
        $afterPerms = $targetUser->getLeadPermissions();

        LeadAuditService::log(
            userId: $admin->id,
            action: 'lead_permission.apply_preset',
            entityType: 'user',
            entityId: $targetUser->id,
            beforeState: $beforePerms,
            afterState: $afterPerms,
            metadata: ['preset' => $preset, 'target_user_email' => $targetUser->email],
            ipAddress: $request->server('REMOTE_ADDR'),
            userAgent: $request->server('HTTP_USER_AGENT')
        );

        flash('success', "Applied '{$preset}' preset to {$targetUser->name}.");
        redirect("/admin/users/{$targetUser->id}/permissions");
    }
}
