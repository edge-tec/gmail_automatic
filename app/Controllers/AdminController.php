<?php
namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Models\User;
use App\Models\Plan;
use App\Models\Payment;
use App\Models\EmailTemplate;
use App\Models\EmailJob;
use App\Models\GmailAccount;
use App\Models\EmailThread;
use App\Models\ScheduledJob;
use App\Models\DailyUsage;
use App\Models\ActivityLog;
use App\Models\FollowupCampaign;
use App\Models\FollowupJob;
use App\Models\AutoReplyRecipient;
use App\Models\SkippedEmailLog;
use App\Models\SystemSetting;
use App\Services\MailService;

class AdminController {
    public function index(): string {
        $totalUsers = (int)(Database::first("SELECT COUNT(*) as c FROM users")['c'] ?? 0);
        $totalAccounts = (int)(Database::first("SELECT COUNT(*) as c FROM gmail_accounts")['c'] ?? 0);
        $activeAccounts = (int)(Database::first("SELECT COUNT(*) as c FROM gmail_accounts WHERE status = 'connected'")['c'] ?? 0);
        
        $totalThreads = (int)(Database::first("SELECT COUNT(*) as c FROM email_threads")['c'] ?? 0);
        $totalReplies = (int)(Database::first("SELECT SUM(reply_count) as c FROM daily_usage")['c'] ?? 0);
        $totalFollowups = (int)(Database::first("SELECT SUM(followup_count) as c FROM daily_usage")['c'] ?? 0);
        $totalFollowupMessages = (int)(Database::first("SELECT SUM(followup_messages_count) as c FROM daily_usage")['c'] ?? 0);
        
        $todayCampaignsCount = FollowupCampaign::countTodayCampaigns();
        $todayFollowupMessages = (int)(Database::first("SELECT SUM(followup_messages_count) as c FROM daily_usage WHERE usage_date = :dt", ['dt' => date('Y-m-d')])['c'] ?? 0);
        $duplicateEmailsPrevented = (int)(Database::first("SELECT COUNT(*) as c FROM activity_logs WHERE message LIKE '%Duplicate%' OR message LIKE '%duplicate%'")['c'] ?? 0);
        $activeFollowupCampaigns = FollowupCampaign::countActive();
        $cancelledFollowupCampaigns = FollowupCampaign::countCancelled();

        // Auto-Reply Duplicate Traffic Stats
        $uniqueTrafficToday = AutoReplyRecipient::countUniqueTrafficTodayAdmin();
        $autoRepliesToday = (int)(Database::first("SELECT SUM(reply_count) as c FROM daily_usage WHERE usage_date = :dt", ['dt' => date('Y-m-d')])['c'] ?? 0);
        $pendingAutoReplies = AutoReplyRecipient::countPendingAdmin();
        $failedAutoReplies = (int)(Database::first("SELECT COUNT(*) as c FROM scheduled_jobs WHERE job_type = 'auto_reply' AND status = 'failed'")['c'] ?? 0);

        $pendingJobs = (int)(Database::first("SELECT COUNT(*) as c FROM scheduled_jobs WHERE status = 'pending'")['c'] ?? 0);
        $failedJobs = (int)(Database::first("SELECT COUNT(*) as c FROM scheduled_jobs WHERE status = 'failed'")['c'] ?? 0);

        $totalRevenue = (float)(Database::first("SELECT SUM(amount) as s FROM payments WHERE status = 'paid'")['s'] ?? 0);
        $activeSubscriptions = (int)(Database::first("SELECT COUNT(*) as c FROM users WHERE subscription_status = 'active'")['c'] ?? 0);
        $activeTrials = (int)(Database::first("SELECT COUNT(*) as c FROM users WHERE trial_status = 'active'")['c'] ?? 0);

        // Notifications & Action Items
        $pendingPayments = Payment::getPendingManual(10);
        $pendingPaymentsCount = count($pendingPayments);
        
        $recentRegistrations = Database::query("SELECT * FROM users ORDER BY created_at DESC LIMIT 5");
        $newUsersTodayCount = (int)(Database::first("SELECT COUNT(*) as c FROM users WHERE DATE(created_at) = CURRENT_DATE")['c'] ?? 0);

        $recentLogs = ActivityLog::getLatest(20);
        $recentPayments = Payment::all(10);
        $globalAutomation = SystemSetting::get('global_automation_enabled', '1');
        $cronLastRun = SystemSetting::get('cron_last_run', 'Never');

        return View::render('admin/index', [
            'totalUsers' => $totalUsers,
            'totalAccounts' => $totalAccounts,
            'activeAccounts' => $activeAccounts,
            'totalThreads' => $totalThreads,
            'totalReplies' => $totalReplies,
            'totalFollowups' => $totalFollowups,
            'totalFollowupMessages' => $totalFollowupMessages,
            'todayCampaignsCount' => $todayCampaignsCount,
            'todayFollowupMessages' => $todayFollowupMessages,
            'duplicateEmailsPrevented' => $duplicateEmailsPrevented,
            'activeFollowupCampaigns' => $activeFollowupCampaigns,
            'cancelledFollowupCampaigns' => $cancelledFollowupCampaigns,
            'uniqueTrafficToday' => $uniqueTrafficToday,
            'autoRepliesToday' => $autoRepliesToday,
            'pendingAutoReplies' => $pendingAutoReplies,
            'failedAutoReplies' => $failedAutoReplies,
            'pendingJobs' => $pendingJobs,
            'failedJobs' => $failedJobs,
            'totalRevenue' => $totalRevenue,
            'activeSubscriptions' => $activeSubscriptions,
            'activeTrials' => $activeTrials,
            'pendingPayments' => $pendingPayments,
            'pendingPaymentsCount' => $pendingPaymentsCount,
            'recentRegistrations' => $recentRegistrations,
            'newUsersTodayCount' => $newUsersTodayCount,
            'recentLogs' => $recentLogs,
            'recentPayments' => $recentPayments,
            'globalAutomation' => $globalAutomation,
            'cronLastRun' => $cronLastRun,
        ]);
    }

    public function users(?Request $request = null): string {
        $search = trim((string)($request ? $request->input('q', '') : ''));
        $page = max(1, (int)($request ? $request->input('page', 1) : 1));
        $perPage = 25;

        $whereParts = [];
        $params = [];
        if ($search !== '') {
            $orParts = ['name LIKE :q_name', 'email LIKE :q_email'];
            $params['q_name'] = '%' . $search . '%';
            $params['q_email'] = '%' . $search . '%';
            $cleanId = ltrim($search, '#');
            if ($cleanId !== '' && ctype_digit($cleanId)) {
                $orParts[] = 'id = :q_id';
                $params['q_id'] = (int)$cleanId;
            }
            $whereParts[] = '(' . implode(' OR ', $orParts) . ')';
        }

        $whereSql = !empty($whereParts) ? ('WHERE ' . implode(' AND ', $whereParts)) : '';
        $totalUsers = (int)(Database::first("SELECT COUNT(*) as c FROM users {$whereSql}", $params)['c'] ?? 0);
        $totalPages = max(1, (int)ceil($totalUsers / $perPage));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $offset = ($page - 1) * $perPage;

        $rows = Database::query(
            "SELECT * FROM users {$whereSql} ORDER BY id DESC LIMIT {$perPage} OFFSET {$offset}",
            $params
        );
        $users = array_map([User::class, 'fromRow'], $rows);
        $plans = Plan::all();

        return View::render('admin/users', [
            'users' => $users,
            'plans' => $plans,
            'search' => $search,
            'page' => $page,
            'perPage' => $perPage,
            'totalUsers' => $totalUsers,
            'totalPages' => $totalPages,
        ]);
    }

    public function createUser(Request $request): void {
        $name = trim($request->input('name', ''));
        $email = strtolower(trim($request->input('email', '')));
        $password = $request->input('password', '');
        $role = $request->input('role', 'user');
        $status = $request->input('status', 'active');
        $planId = (int)$request->input('plan_id', 0);

        if (empty($name) || strlen($name) < 2) {
            flash('error', 'Please enter a valid user name.');
            redirect('/admin/users');
            return;
        }

        if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            flash('error', 'Please enter a valid email address.');
            redirect('/admin/users');
            return;
        }

        if (empty($password) || strlen($password) < 6) {
            flash('error', 'Password must be at least 6 characters.');
            redirect('/admin/users');
            return;
        }

        $existing = User::findByEmail($email);
        if ($existing) {
            flash('error', "A user with email {$email} already exists.");
            redirect('/admin/users');
            return;
        }

        $plan = $planId ? Plan::find($planId) : null;

        try {
            $user = User::create([
                'name' => $name,
                'email' => $email,
                'password' => password_hash($password, PASSWORD_BCRYPT),
                'role' => in_array($role, ['user', 'admin']) ? $role : 'user',
                'status' => in_array($status, ['active', 'suspended']) ? $status : 'active',
                'plan_id' => $plan ? $plan->id : null,
                'plan_type' => $plan ? $plan->slug : 'free',
                'subscription_status' => $plan ? 'active' : 'inactive',
                'gmail_limit' => $plan ? $plan->gmail_limit : 1,
                'can_bulk_send' => ($request->input('can_bulk_send', '0') === '1' || ($plan && $plan->slug === 'professional')) ? 1 : 0,
                'subscription_started_at' => $plan ? date('Y-m-d H:i:s') : null,
                'subscription_expires_at' => $plan ? date('Y-m-d H:i:s', strtotime('+1 month')) : null,
            ]);

            logger("Admin created user account: {$email}", 'info', Auth::id());
            flash('success', "User [{$name}] created successfully!");
        } catch (\Throwable $e) {
            error_log("Failed creating user account: " . $e->getMessage());
            flash('error', "Could not create user: " . $e->getMessage());
        }
        redirect('/admin/users');
    }

    public function updateUser(Request $request, int $id): void {
        $user = User::find($id);
        if (!$user) {
            flash('error', 'User not found.');
            redirect('/admin/users');
            return;
        }

        $name = trim($request->input('name', ''));
        $email = strtolower(trim($request->input('email', '')));
        $password = $request->input('password', '');
        $role = $request->input('role', $user->role);
        $status = $request->input('status', $user->status);
        $planId = (int)$request->input('plan_id', 0);
        $gmailLimit = (int)$request->input('gmail_limit', $user->gmail_limit);
        $subscriptionStatus = $request->input('subscription_status', $user->subscription_status);
        $trialStatus = $request->input('trial_status', $user->trial_status);
        $resetTrial = $request->input('reset_trial', '0') === '1';
        $plan = $planId ? Plan::find($planId) : null;
        $canBulkSendInput = $request->input('can_bulk_send', '0') === '1';
        $canBulkSend = ($canBulkSendInput || ($plan && $plan->slug === 'professional')) ? 1 : 0;

        if (empty($name)) {
            flash('error', 'Full Name is required.');
            redirect('/admin/users');
            return;
        }

        if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            flash('error', 'Please provide a valid email address.');
            redirect('/admin/users');
            return;
        }

        $existingUser = User::findByEmail($email);
        if ($existingUser && (int)$existingUser->id !== (int)$user->id) {
            flash('error', "The email {$email} is already in use by another user account.");
            redirect('/admin/users');
            return;
        }

        $dataToUpdate = [
            'name' => $name,
            'email' => $email,
            'role' => ($user->id === Auth::id()) ? 'admin' : (in_array($role, ['user', 'admin']) ? $role : 'user'),
            'status' => ($user->id === Auth::id()) ? 'active' : (in_array($status, ['active', 'suspended']) ? $status : 'active'),
            'plan_id' => $plan ? $plan->id : null,
            'plan_type' => $plan ? $plan->slug : 'free',
            'subscription_status' => $subscriptionStatus,
            'gmail_limit' => $plan ? $plan->gmail_limit : max($gmailLimit, 1),
            'can_bulk_send' => $canBulkSend,
            'trial_status' => $trialStatus,
        ];

        if ($subscriptionStatus === 'active') {
            if (empty($user->subscription_expires_at) || ($plan && $user->plan_id !== $plan->id)) {
                $dataToUpdate['subscription_started_at'] = $user->subscription_started_at ?: date('Y-m-d H:i:s');
                $dataToUpdate['subscription_expires_at'] = date('Y-m-d H:i:s', strtotime('+1 month'));
                $dataToUpdate['trial_status'] = 'converted';
            }
        }

        if ($resetTrial) {
            $dataToUpdate['trial_used'] = 0;
            $dataToUpdate['trial_status'] = 'not_started';
            $dataToUpdate['trial_started_at'] = null;
            $dataToUpdate['trial_ends_at'] = null;
        }

        if (!empty($password)) {
            $dataToUpdate['password'] = password_hash($password, PASSWORD_BCRYPT);
        }

        try {
            $user->update($dataToUpdate);
            logger("Admin updated user ID #{$user->id} subscription & settings", 'info', Auth::id());
            flash('success', "User [{$name}] updated successfully!");
        } catch (\Throwable $e) {
            error_log("Error updating user ID #{$id}: " . $e->getMessage());
            flash('error', "Failed to update user: " . $e->getMessage());
        }
        redirect('/admin/users');
    }

    public function deleteUser(Request $request, int $id): void {
        $user = User::find($id);
        if (!$user || $user->id === Auth::id()) {
            flash('error', 'Cannot delete this user.');
            redirect('/admin/users');
            return;
        }

        $reason = trim($request->input('deletion_reason', 'Account closed upon administrative review.'));
        $targetEmail = $user->email;
        $targetName = $user->name;

        // Clean up user data
        Database::execute("DELETE FROM activity_logs WHERE user_id = :uid", ['uid' => $id]);
        Database::execute("DELETE FROM auto_reply_recipients WHERE gmail_account_id IN (SELECT id FROM gmail_accounts WHERE user_id = :uid)", ['uid' => $id]);
        Database::execute("DELETE FROM email_messages WHERE user_id = :uid", ['uid' => $id]);
        Database::execute("DELETE FROM gmail_accounts WHERE user_id = :uid", ['uid' => $id]);
        Database::execute("DELETE FROM automation_settings WHERE user_id = :uid", ['uid' => $id]);
        Database::execute("DELETE FROM scheduled_jobs WHERE user_id = :uid", ['uid' => $id]);
        Database::execute("DELETE FROM followup_jobs WHERE user_id = :uid", ['uid' => $id]);
        Database::execute("DELETE FROM skipped_email_logs WHERE user_id = :uid", ['uid' => $id]);
        Database::execute("DELETE FROM payments WHERE user_id = :uid", ['uid' => $id]);
        $user->delete();

        // Send goodbye / account closure notification
        \App\Services\EmailNotificationService::notifyAccountDeleted($targetEmail, $targetName, $reason);

        logger("Admin deleted user ID #{$id} ({$targetEmail}). Reason: {$reason}", 'warning', Auth::id());
        flash('success', "User account [{$targetName}] and associated data permanently deleted.");
        redirect('/admin/users');
    }

    public function toggleUserStatus(Request $request, int $id): void {
        $user = User::find($id);
        if (!$user || $user->id === Auth::id()) {
            flash('error', 'Cannot change status of this user.');
            redirect('/admin/users');
            return;
        }

        $newStatus = $user->status === 'active' ? 'suspended' : 'active';
        $user->update(['status' => $newStatus]);

        if ($newStatus === 'suspended') {
            \App\Services\EmailNotificationService::notifyAccountSuspended($user, 'Account suspended by administrator.');
        } else {
            \App\Services\EmailNotificationService::notifyAccountReactivated($user);
        }

        logger("Admin changed user #{$user->id} status to {$newStatus}", 'info', Auth::id());
        flash('success', "User status updated to {$newStatus}.");
        redirect('/admin/users');
    }

    public function toggleBulkPermission(Request $request, int $id): void {
        $user = User::find($id);
        if (!$user) {
            flash('error', 'User not found.');
            redirect('/admin/users');
            return;
        }

        try {
            $newState = (int)($user->can_bulk_send ?? 0) === 1 ? 0 : 1;
            $user->update(['can_bulk_send' => $newState]);

            $actionText = $newState === 1 ? 'granted to' : 'revoked from';
            logger("Admin {$actionText} bulk sender permission for user #{$user->id} ({$user->email})", 'info', Auth::id());
            flash('success', "Bulk Sender permission successfully {$actionText} [{$user->name}].");
        } catch (\Throwable $e) {
            error_log("Failed toggling bulk permission for user #{$id}: " . $e->getMessage());
            flash('error', "Could not toggle bulk permission: " . $e->getMessage());
        }
        redirect('/admin/users');
    }

    public function impersonateUser(Request $request, int $id): void {
        $user = User::find($id);
        if (!$user || $user->id === Auth::id()) {
            flash('error', 'Cannot log in as this user account.');
            redirect('/admin/users');
            return;
        }

        $adminId = Auth::id();
        Auth::impersonate($user);

        logger("Admin #{$adminId} logged in as user #{$user->id} ({$user->email})", 'info', $user->id);
        flash('success', "You are now logged in as [{$user->name}] ({$user->email}). You can switch back to your Admin account anytime using the top bar.");
        redirect('/dashboard');
    }

    public function leaveImpersonation(Request $request): void {
        $admin = Auth::leaveImpersonation();
        if ($admin) {
            flash('success', "Welcome back, {$admin->name}! You have returned to your Admin account.");
        }
        redirect('/admin/users');
    }

    // --- Email Notification Logs & Resend ---
    public function emailLogs(Request $request): string {
        $status = $request->query('status');
        $logs = EmailJob::all(100, $status);
        return View::render('admin/email_logs', [
            'logs' => $logs,
            'currentStatus' => $status,
        ]);
    }

    public function resendEmailJob(Request $request, int $id): void {
        $job = EmailJob::find($id);
        if (!$job) {
            flash('error', 'Email job record not found.');
            redirect('/admin/email-logs');
            return;
        }

        $job->resend();
        flash('success', "Email notification #{$id} queued for retry delivery via SMTP.");
        redirect('/admin/email-logs');
    }

    // --- SMTP Settings ---
    public function smtp(): string {
        $config = MailService::getConfig();
        return View::render('admin/smtp', ['config' => $config]);
    }

    public function updateSmtp(Request $request): void {
        SystemSetting::set('smtp_enabled', $request->input('smtp_enabled') ? '1' : '0');
        SystemSetting::set('smtp_host', trim($request->input('smtp_host', '')));
        SystemSetting::set('smtp_port', trim($request->input('smtp_port', '587')));
        SystemSetting::set('smtp_username', trim($request->input('smtp_username', '')));
        
        $password = $request->input('smtp_password');
        if (!empty($password)) {
            SystemSetting::set('smtp_password', $password);
        }

        SystemSetting::set('smtp_encryption', $request->input('smtp_encryption', 'tls'));
        SystemSetting::set('smtp_from_name', trim($request->input('smtp_from_name', 'Gmail Automation')));
        SystemSetting::set('smtp_from_email', trim($request->input('smtp_from_email', 'support@2xbets.net')));

        logger("Admin updated SMTP Server settings", 'info', Auth::id());
        flash('success', 'SMTP server settings saved successfully.');
        redirect('/admin/smtp');
    }

    public function testSmtpConnection(Request $request): void {
        $host = trim($request->input('smtp_host', ''));
        $port = trim($request->input('smtp_port', ''));
        $username = trim($request->input('smtp_username', ''));
        $password = $request->input('smtp_password');
        $encryption = $request->input('smtp_encryption', 'tls');

        $cfg = MailService::getConfig();
        if (!empty($host)) {
            $cfg['host'] = $host;
            $cfg['port'] = (int)$port;
            $cfg['username'] = $username;
            if (!empty($password)) {
                $cfg['password'] = $password;
            }
            $cfg['encryption'] = $encryption;
        }

        $testResult = MailService::testConnection($cfg);
        if ($testResult['success']) {
            flash('success', $testResult['message']);
        } else {
            flash('error', $testResult['message']);
        }

        redirect('/admin/smtp');
    }

    public function testSmtp(Request $request): void {
        $testEmail = trim($request->input('test_email', ''));
        if (empty($testEmail) || !filter_var($testEmail, FILTER_VALIDATE_EMAIL)) {
            flash('error', 'Please enter a valid recipient email for test message.');
            redirect('/admin/smtp');
            return;
        }

        $cfg = MailService::getConfig();
        $testResult = MailService::testConnection($cfg);

        if (!$testResult['success']) {
            flash('error', $testResult['message']);
            redirect('/admin/smtp');
            return;
        }

        try {
            $html = "<h3>SMTP Test Connection Successful</h3><p>This is a test notification email sent from your <strong>Gmail Automation SaaS Platform</strong>.</p><p>Time: " . date('Y-m-d H:i:s') . "</p>";
            MailService::send($testEmail, "SMTP Connection Test - Gmail Automation", $html, "Test Recipient", $cfg);
            flash('success', "SMTP Connection verified and test email sent to {$testEmail} successfully!");
        } catch (\Throwable $e) {
            flash('error', 'SMTP Connection succeeded, but sending test email failed: ' . $e->getMessage());
        }

        redirect('/admin/smtp');
    }

    // --- Trial Settings ---
    public function trial(): string {
        $enabled = (bool)(int)SystemSetting::get('trial_enabled', '1');
        $duration = (int)SystemSetting::get('trial_duration_days', '14');
        $limit = (int)SystemSetting::get('trial_gmail_limit', '5');
        $onePerUser = (bool)(int)SystemSetting::get('trial_one_per_user', '1');

        return View::render('admin/trial', [
            'trialEnabled' => $enabled,
            'trialDuration' => $duration,
            'trialLimit' => $limit,
            'trialOnePerUser' => $onePerUser,
        ]);
    }

    public function updateTrial(Request $request): void {
        $enabled = $request->input('trial_enabled') ? '1' : '0';
        $duration = max(1, (int)$request->input('trial_duration_days', 14));
        $limit = max(1, (int)$request->input('trial_gmail_limit', 5));
        $onePerUser = $request->input('trial_one_per_user') ? '1' : '0';

        SystemSetting::set('trial_enabled', $enabled);
        SystemSetting::set('trial_duration_days', (string)$duration);
        SystemSetting::set('trial_gmail_limit', (string)$limit);
        SystemSetting::set('trial_one_per_user', $onePerUser);

        logger("Admin updated Free Trial parameters ({$duration} days, {$limit} accounts)", 'info', Auth::id());
        flash('success', 'Free trial configuration updated successfully.');
        redirect('/admin/trial');
    }

    // --- Subscription Plans ---
    public function plans(): string {
        $plans = Plan::all();
        return View::render('admin/plans', ['plans' => $plans]);
    }

    public function updatePlan(Request $request, int $id): void {
        $plan = Plan::find($id);
        if (!$plan) {
            flash('error', 'Plan not found.');
            redirect('/admin/plans');
            return;
        }

        $name = trim($request->input('name', $plan->name));
        $price = (float)$request->input('price', $plan->price);
        $period = $request->input('billing_period', $plan->billing_period);
        $gmailLimit = (int)$request->input('gmail_limit', $plan->gmail_limit);
        $stripePriceId = trim($request->input('stripe_price_id', ''));
        $isPopular = $request->input('is_popular') ? 1 : 0;
        $isActive = $request->input('is_active') ? 1 : 0;
        $featuresText = trim($request->input('features', ''));

        $featuresArray = array_filter(array_map('trim', explode("\n", str_replace("\r", "", $featuresText))));

        $plan->update([
            'name' => $name,
            'price' => $price,
            'billing_period' => $period,
            'gmail_limit' => $gmailLimit,
            'stripe_price_id' => $stripePriceId ?: null,
            'is_popular' => $isPopular,
            'is_active' => $isActive,
            'features' => json_encode($featuresArray, JSON_UNESCAPED_UNICODE),
        ]);

        logger("Admin updated subscription plan {$plan->slug} ($ {$price})", 'info', Auth::id());
        flash('success', "Plan [{$name}] updated successfully!");
        redirect('/admin/plans');
    }

    // --- Email Templates ---
    public function emailTemplates(): string {
        $templates = EmailTemplate::all();
        return View::render('admin/email_templates', ['templates' => $templates]);
    }

    public function updateEmailTemplate(Request $request, int $id): void {
        $tpl = EmailTemplate::find($id);
        if (!$tpl) {
            flash('error', 'Template not found.');
            redirect('/admin/email-templates');
            return;
        }

        $subject = trim($request->input('subject', $tpl->subject));
        $body = $request->input('body', $tpl->body);
        $isEnabled = $request->input('is_enabled') ? 1 : 0;

        $tpl->update([
            'subject' => $subject,
            'body' => $body,
            'is_enabled' => $isEnabled,
        ]);

        logger("Admin updated email template {$tpl->slug}", 'info', Auth::id());
        flash('success', "Email Template [{$tpl->name}] updated successfully!");
        redirect('/admin/email-templates');
    }

    // --- Payment Gateways (Stripe, bKash, Nagad) ---
    public function gateways(): string {
        $stripeEnabled = (bool)(int)SystemSetting::get('stripe_enabled', '1');
        $stripePubKey = SystemSetting::get('stripe_publishable_key', '');
        $stripeSecKey = SystemSetting::get('stripe_secret_key', '');
        $stripeWebhook = SystemSetting::get('stripe_webhook_secret', '');

        // bKash
        $bkashEnabled = (bool)(int)SystemSetting::get('bkash_enabled', '1');
        $bkashType = SystemSetting::get('bkash_type', 'manual_number');
        $bkashNumber = SystemSetting::get('bkash_number', '01611195794');
        $bkashAccType = SystemSetting::get('bkash_account_type', 'Personal');
        $bkashRate = SystemSetting::get('bkash_exchange_rate', '120');
        $bkashInstructions = SystemSetting::get('bkash_instructions', 'Send Money to bKash Personal Number: 01611195794. Enter your Sender Phone Number & TrxID below to submit verification.');
        $bkashAppKey = SystemSetting::get('bkash_app_key', '');
        $bkashAppSecret = SystemSetting::get('bkash_app_secret', '');
        $bkashUsername = SystemSetting::get('bkash_username', '');
        $bkashPassword = SystemSetting::get('bkash_password', '');

        // Nagad
        $nagadEnabled = (bool)(int)SystemSetting::get('nagad_enabled', '1');
        $nagadType = SystemSetting::get('nagad_type', 'manual_number');
        $nagadNumber = SystemSetting::get('nagad_number', '01611195794');
        $nagadAccType = SystemSetting::get('nagad_account_type', 'Personal');
        $nagadRate = SystemSetting::get('nagad_exchange_rate', '120');
        $nagadInstructions = SystemSetting::get('nagad_instructions', 'Send Money to Nagad Personal Number: 01611195794. Enter your Sender Phone Number & TrxID below to submit verification.');
        $nagadMerchantId = SystemSetting::get('nagad_merchant_id', '');
        $nagadPublicKey = SystemSetting::get('nagad_public_key', '');
        $nagadPrivateKey = SystemSetting::get('nagad_private_key', '');

        return View::render('admin/gateways', [
            'stripe' => [
                'enabled' => $stripeEnabled,
                'publishable_key' => $stripePubKey,
                'secret_key' => $stripeSecKey,
                'webhook_secret' => $stripeWebhook,
            ],
            'bkash' => [
                'enabled' => $bkashEnabled,
                'type' => $bkashType,
                'number' => $bkashNumber,
                'account_type' => $bkashAccType,
                'rate' => $bkashRate,
                'instructions' => $bkashInstructions,
                'app_key' => $bkashAppKey,
                'app_secret' => $bkashAppSecret,
                'username' => $bkashUsername,
                'password' => $bkashPassword,
            ],
            'nagad' => [
                'enabled' => $nagadEnabled,
                'type' => $nagadType,
                'number' => $nagadNumber,
                'account_type' => $nagadAccType,
                'rate' => $nagadRate,
                'instructions' => $nagadInstructions,
                'merchant_id' => $nagadMerchantId,
                'public_key' => $nagadPublicKey,
                'private_key' => $nagadPrivateKey,
            ],
        ]);
    }

    public function updateGateways(Request $request): void {
        // Stripe
        SystemSetting::set('stripe_enabled', $request->input('stripe_enabled') ? '1' : '0');
        SystemSetting::set('stripe_publishable_key', trim($request->input('stripe_publishable_key', '')));
        $secKey = $request->input('stripe_secret_key');
        if (!empty($secKey)) {
            SystemSetting::set('stripe_secret_key', trim($secKey));
        }
        $whSec = $request->input('stripe_webhook_secret');
        if (!empty($whSec)) {
            SystemSetting::set('stripe_webhook_secret', trim($whSec));
        }

        // bKash
        SystemSetting::set('bkash_enabled', $request->input('bkash_enabled') ? '1' : '0');
        SystemSetting::set('bkash_type', $request->input('bkash_type', 'manual_number'));
        SystemSetting::set('bkash_number', trim($request->input('bkash_number', '01611195794')));
        SystemSetting::set('bkash_account_type', $request->input('bkash_account_type', 'Personal'));
        SystemSetting::set('bkash_exchange_rate', trim($request->input('bkash_exchange_rate', '120')));
        SystemSetting::set('bkash_instructions', trim($request->input('bkash_instructions', '')));
        SystemSetting::set('bkash_app_key', trim($request->input('bkash_app_key', '')));
        $bkashSec = $request->input('bkash_app_secret');
        if (!empty($bkashSec)) {
            SystemSetting::set('bkash_app_secret', trim($bkashSec));
        }
        SystemSetting::set('bkash_username', trim($request->input('bkash_username', '')));
        $bkashPass = $request->input('bkash_password');
        if (!empty($bkashPass)) {
            SystemSetting::set('bkash_password', trim($bkashPass));
        }

        // Nagad
        SystemSetting::set('nagad_enabled', $request->input('nagad_enabled') ? '1' : '0');
        SystemSetting::set('nagad_type', $request->input('nagad_type', 'manual_number'));
        SystemSetting::set('nagad_number', trim($request->input('nagad_number', '01611195794')));
        SystemSetting::set('nagad_account_type', $request->input('nagad_account_type', 'Personal'));
        SystemSetting::set('nagad_exchange_rate', trim($request->input('nagad_exchange_rate', '120')));
        SystemSetting::set('nagad_instructions', trim($request->input('nagad_instructions', '')));
        SystemSetting::set('nagad_merchant_id', trim($request->input('nagad_merchant_id', '')));
        $nagadPub = $request->input('nagad_public_key');
        if (!empty($nagadPub)) {
            SystemSetting::set('nagad_public_key', trim($nagadPub));
        }
        $nagadPriv = $request->input('nagad_private_key');
        if (!empty($nagadPriv)) {
            SystemSetting::set('nagad_private_key', trim($nagadPriv));
        }

        logger("Admin updated Payment Gateway settings (Stripe, bKash, Nagad)", 'info', Auth::id());
        flash('success', 'Payment gateway configurations saved successfully.');
        redirect('/admin/gateways');
    }

    // --- Payments & Billing History ---
    public function payments(): string {
        $payments = Payment::all(100);
        return View::render('admin/payments', ['payments' => $payments]);
    }

    public function approvePayment(Request $request, int $id): void {
        $payment = Payment::find($id);
        if (!$payment) {
            flash('error', 'Payment record not found.');
            redirect('/admin/payments');
            return;
        }

        $notes = trim($request->input('admin_notes', 'Manually verified and approved by Admin.'));
        $payment->approve(Auth::id(), $notes);

        flash('success', "Payment #{$payment->id} approved and subscription activated successfully!");
        redirect('/admin/payments');
    }

    public function rejectPayment(Request $request, int $id): void {
        $payment = Payment::find($id);
        if (!$payment) {
            flash('error', 'Payment record not found.');
            redirect('/admin/payments');
            return;
        }

        $reason = trim($request->input('admin_notes', 'Payment verification rejected.'));
        $payment->reject($reason);

        flash('warning', "Payment #{$payment->id} has been marked as rejected.");
        redirect('/admin/payments');
    }

    // --- General Settings ---
    public function settings(): string {
        $settings = SystemSetting::all();
        return View::render('admin/settings', ['settings' => $settings]);
    }

    public function updateSettings(Request $request): void {
        $clientId = trim($request->input('google_client_id', ''));
        $clientSecret = trim($request->input('google_client_secret', ''));
        $redirectUri = trim($request->input('google_redirect_uri', ''));
        $pubsubTopic = trim($request->input('google_pubsub_topic', ''));
        $pubsubToken = trim($request->input('google_pubsub_token', ''));
        $globalAutomation = $request->input('global_automation_enabled', '1');
        
        $stripePubKey = trim($request->input('stripe_publishable_key', ''));
        $stripeSecKey = trim($request->input('stripe_secret_key', ''));
        $stripeWebhook = trim($request->input('stripe_webhook_secret', ''));

        SystemSetting::set('google_client_id', $clientId);
        SystemSetting::set('google_client_secret', $clientSecret);
        SystemSetting::set('google_redirect_uri', $redirectUri);
        SystemSetting::set('google_pubsub_topic', $pubsubTopic);
        SystemSetting::set('google_pubsub_token', $pubsubToken);
        SystemSetting::set('global_automation_enabled', $globalAutomation ? '1' : '0');

        SystemSetting::set('stripe_publishable_key', $stripePubKey);
        if (!empty($stripeSecKey)) {
            SystemSetting::set('stripe_secret_key', $stripeSecKey);
        }
        if (!empty($stripeWebhook)) {
            SystemSetting::set('stripe_webhook_secret', $stripeWebhook);
        }

        flash('success', 'System, Google OAuth & Stripe settings saved successfully.');
        redirect('/admin/settings');
    }

    public function logs(): string {
        $logs = ActivityLog::getLatest(100);
        return View::render('admin/logs', ['logs' => $logs]);
    }

    public function filters(): string {
        $blacklistEmails = SystemSetting::get('blacklist_emails', '');
        $blacklistDomains = SystemSetting::get('blacklist_domains', '');
        $blacklistKeywords = SystemSetting::get('blacklist_keywords', '');

        return View::render('admin/filters', [
            'blacklistEmails' => $blacklistEmails,
            'blacklistDomains' => $blacklistDomains,
            'blacklistKeywords' => $blacklistKeywords,
        ]);
    }

    public function updateFilters(Request $request): void {
        $emails = trim($request->input('blacklist_emails', ''));
        $domains = trim($request->input('blacklist_domains', ''));
        $keywords = trim($request->input('blacklist_keywords', ''));

        SystemSetting::set('blacklist_emails', $emails);
        SystemSetting::set('blacklist_domains', $domains);
        SystemSetting::set('blacklist_keywords', $keywords);

        logger("Admin updated system-wide blacklist filters", 'info', Auth::id());
        flash('success', 'Blacklist filters and skip rules updated successfully!');
        redirect('/admin/filters');
    }

    public function toggleGlobalAutomation(Request $request): void {
        $current = SystemSetting::get('global_automation_enabled', '1');
        $new = $current === '1' ? '0' : '1';
        SystemSetting::set('global_automation_enabled', $new);
        flash('success', 'Global Automation ' . ($new === '1' ? 'Enabled' : 'Disabled') . ' system-wide.');
        redirect('/admin');
    }

    public function skippedEmails(Request $request): string {
        $skipType = $request->input('type');
        $dateRange = $request->input('date_range', 'all');
        $search = $request->input('search');
        $userId = $request->input('user_id') ? (int)$request->input('user_id') : null;
        $page = max(1, (int)$request->input('page', 1));
        $limit = 30;
        $offset = ($page - 1) * $limit;

        $filters = [
            'user_id' => $userId,
            'skip_type' => $skipType,
            'date_range' => $dateRange,
            'search' => $search,
        ];

        $totalItems = SkippedEmailLog::countAdmin($filters);
        $logs = SkippedEmailLog::allAdmin($filters, $limit, $offset);
        $stats = SkippedEmailLog::getStatsAdmin();
        $totalPages = max(1, (int)ceil($totalItems / $limit));
        $users = User::all();

        return View::render('admin/skipped_emails', [
            'logs' => $logs,
            'users' => $users,
            'stats' => $stats,
            'filters' => $filters,
            'currentPage' => $page,
            'totalPages' => $totalPages,
            'totalItems' => $totalItems,
        ]);
    }

    /**
     * Admin Database Clear & Duplicate Reset:
     * Clears all duplicate traffic logs and resets historical completed sender states in auto_reply_recipients.
     * All previous duplicate senders become brand new traffic and can start from Reply #1 again.
     * Scoped safely: does NOT delete users, credentials, payments, subscriptions, or settings.
     */
    public function clearDuplicateTraffic(Request $request): void {
        $accountId = $request->input('account_id') ? (int)$request->input('account_id') : null;
        $userId = $request->input('user_id') ? (int)$request->input('user_id') : null;

        try {
            if ($accountId) {
                Database::execute("DELETE FROM skipped_email_logs WHERE gmail_account_id = :acc", ['acc' => $accountId]);
                Database::execute("DELETE FROM auto_reply_recipients WHERE gmail_account_id = :acc", ['acc' => $accountId]);
                logger("Admin reset duplicate traffic history for Gmail Account #{$accountId}", 'info', Auth::id(), $accountId);
            } elseif ($userId) {
                Database::execute("DELETE FROM skipped_email_logs WHERE user_id = :uid", ['uid' => $userId]);
                Database::execute("DELETE FROM auto_reply_recipients WHERE user_id = :uid", ['uid' => $userId]);
                logger("Admin reset duplicate traffic history for User #{$userId}", 'info', Auth::id());
            } else {
                Database::execute("DELETE FROM skipped_email_logs");
                Database::execute("DELETE FROM auto_reply_recipients");
                logger("Admin reset duplicate traffic history system-wide", 'info', Auth::id());
            }

            flash('success', 'Duplicate traffic and lead history has been completely reset. All previous senders will now be treated as new traffic.');
        } catch (\Throwable $e) {
            logger("Failed to clear duplicate traffic history: " . $e->getMessage(), 'error', Auth::id());
            flash('error', 'Failed to reset duplicate traffic history: ' . $e->getMessage());
        }

        redirect($request->input('redirect_to', '/admin/skipped-emails'));
    }

    // --- Bulk Email Campaigns Admin Control ---
    public function campaigns(): string {
        $campaigns = \App\Models\EmailCampaign::all();
        $accounts = \App\Models\GmailAccount::allActive();

        $suppressions = \App\Models\EmailCampaignSuppression::all();
        $dailyUsage = Database::query("
            SELECT u.*, g.gmail_email, usr.email as user_email
            FROM gmail_campaign_daily_usage u
            JOIN gmail_accounts g ON u.gmail_account_id = g.id
            JOIN users usr ON u.user_id = usr.id
            ORDER BY u.usage_date DESC, u.emails_sent DESC
            LIMIT 50
        ");

        $recentSends = Database::query("
            SELECT s.*, c.name as campaign_name, g.gmail_email, r.email as recipient_email
            FROM email_campaign_sends s
            JOIN email_campaigns c ON s.campaign_id = c.id
            JOIN gmail_accounts g ON s.gmail_account_id = g.id
            JOIN email_campaign_recipients r ON s.recipient_id = r.id
            ORDER BY s.id DESC
            LIMIT 50
        ");

        return View::render('admin/campaigns', [
            'campaigns' => $campaigns,
            'accounts' => $accounts,
            'suppressions' => $suppressions,
            'dailyUsage' => $dailyUsage,
            'recentSends' => $recentSends,
        ]);
    }

    public function adminStopCampaign(Request $request, int $id): void {
        $campaign = \App\Models\EmailCampaign::find($id);
        if ($campaign) {
            $campaign->update(['status' => 'cancelled']);
            Database::execute(
                "UPDATE email_campaign_recipients 
                 SET status = 'cancelled' 
                 WHERE campaign_id = :cid AND status IN ('pending', 'queued', 'sending')",
                ['cid' => $campaign->id]
            );
            $campaign->recalculateStats();
            logger("Admin forcefully cancelled Campaign #{$id} ({$campaign->name})", 'warning', Auth::id());
            flash('warning', "Campaign '{$campaign->name}' has been stopped and cancelled by admin.");
        }
        redirect('/admin/campaigns');
    }

    public function adminPauseCampaign(Request $request, int $id): void {
        $campaign = \App\Models\EmailCampaign::find($id);
        if ($campaign) {
            $newStatus = $campaign->status === 'paused' ? 'active' : 'paused';
            $campaign->update(['status' => $newStatus]);
            logger("Admin toggled Campaign #{$id} status to '{$newStatus}'", 'info', Auth::id());
            flash('info', "Campaign '{$campaign->name}' status changed to '{$newStatus}'.");
        }
        redirect('/admin/campaigns');
    }

    /**
     * Export Bulk Campaign Leads to CSV (platform-wide or specific campaign)
     */
    public function exportCampaignLeads(Request $request): void {
        $campaignId = $request->input('campaign_id') ? (int)$request->input('campaign_id') : null;
        $status = $request->input('status');
        $search = trim((string)$request->input('search', ''));

        $where = [];
        $params = [];

        if ($campaignId) {
            $where[] = "ecr.campaign_id = :cid";
            $params['cid'] = $campaignId;
        }

        if ($status && $status !== 'all') {
            $where[] = "ecr.status = :status";
            $params['status'] = $status;
        }

        if ($search !== '') {
            $where[] = "(ecr.email LIKE :search OR ecr.first_name LIKE :search OR ecr.last_name LIKE :search OR ecr.company LIKE :search OR c.name LIKE :search)";
            $params['search'] = '%' . $search . '%';
        }

        $whereSql = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';

        $sql = "
            SELECT 
                ecr.id as lead_id,
                ecr.campaign_id,
                c.name as campaign_name,
                c.user_id,
                u.name as user_name,
                u.email as user_email,
                ecr.email as recipient_email,
                ecr.first_name,
                ecr.last_name,
                ecr.company,
                ecr.custom_field_1,
                ecr.custom_field_2,
                ecr.status,
                ga.gmail_email as sent_via_gmail,
                ecr.sent_at,
                ecr.skip_reason,
                ecr.last_error,
                ecr.created_at
            FROM email_campaign_recipients ecr
            JOIN email_campaigns c ON ecr.campaign_id = c.id
            JOIN users u ON c.user_id = u.id
            LEFT JOIN gmail_accounts ga ON ecr.sent_gmail_account_id = ga.id
            {$whereSql}
            ORDER BY ecr.id ASC
        ";

        $rows = Database::query($sql, $params);

        $filename = $campaignId 
            ? "campaign_{$campaignId}_leads_" . date('Y-m-d_His') . ".csv"
            : "all_bulk_campaign_leads_" . date('Y-m-d_His') . ".csv";

        if (!headers_sent()) {
            header('Content-Type: text/csv; charset=utf-8');
            header("Content-Disposition: attachment; filename=\"{$filename}\"");
        }

        $output = fopen('php://output', 'w');
        fputcsv($output, [
            'Lead ID',
            'Campaign ID',
            'Campaign Name',
            'Owner User ID',
            'Owner Name',
            'Owner Email',
            'Recipient Email',
            'First Name',
            'Last Name',
            'Company',
            'Custom Field 1',
            'Custom Field 2',
            'Status',
            'Sent Via Gmail',
            'Sent At',
            'Skip Reason',
            'Error Details',
            'Imported Date',
        ], ',', '"', '\\');

        foreach ($rows as $row) {
            fputcsv($output, [
                $row['lead_id'],
                $row['campaign_id'],
                $row['campaign_name'],
                $row['user_id'],
                $row['user_name'] ?? '',
                $row['user_email'] ?? '',
                $row['recipient_email'],
                $row['first_name'] ?? '',
                $row['last_name'] ?? '',
                $row['company'] ?? '',
                $row['custom_field_1'] ?? '',
                $row['custom_field_2'] ?? '',
                $row['status'],
                $row['sent_via_gmail'] ?? 'N/A',
                $row['sent_at'] ?? 'N/A',
                $row['skip_reason'] ?? '',
                $row['last_error'] ?? '',
                $row['created_at'] ?? '',
            ], ',', '"', '\\');
        }

        fclose($output);
        if (defined('TESTING') || (getenv('APP_ENV') === 'testing') || (isset($_ENV['APP_ENV']) && $_ENV['APP_ENV'] === 'testing')) {
            return;
        }
        exit;
    }

    /**
     * Export All Auto-Replied Emails List to CSV
     */
    public function exportAutoRepliedEmails(Request $request): void {
        $accountId = $request->input('account_id') ? (int)$request->input('account_id') : null;
        $search = trim((string)$request->input('search', ''));

        // 1. Fetch from scheduled_jobs (job_type = 'auto_reply' AND status = 'completed')
        $whereJobs = ["sj.job_type = 'auto_reply'", "sj.status = 'completed'"];
        $paramsJobs = [];

        if ($accountId) {
            $whereJobs[] = "sj.gmail_account_id = :acc";
            $paramsJobs['acc'] = $accountId;
        }

        if ($search !== '') {
            $whereJobs[] = "(th.sender_email LIKE :search OR th.sender_name LIKE :search OR th.subject LIKE :search OR sj.payload LIKE :search)";
            $paramsJobs['search'] = '%' . $search . '%';
        }

        $whereJobsSql = implode(' AND ', $whereJobs);

        $sqlJobs = "
            SELECT 
                sj.id as record_id,
                sj.gmail_account_id,
                ga.gmail_email as sent_from_gmail,
                u.id as user_id,
                u.name as user_name,
                u.email as user_email,
                COALESCE(th.sender_email, '') as thread_sender_email,
                COALESCE(th.sender_name, '') as thread_sender_name,
                COALESCE(th.subject, '') as thread_subject,
                th.gmail_thread_id,
                sj.payload,
                sj.status,
                COALESCE(sj.processed_at, sj.scheduled_at, sj.created_at) as sent_at
            FROM scheduled_jobs sj
            JOIN gmail_accounts ga ON sj.gmail_account_id = ga.id
            JOIN users u ON ga.user_id = u.id
            LEFT JOIN email_threads th ON sj.thread_id = th.id
            WHERE {$whereJobsSql}
            ORDER BY COALESCE(sj.processed_at, sj.scheduled_at, sj.created_at) DESC
        ";

        $jobs = Database::query($sqlJobs, $paramsJobs);

        // 2. Fetch from auto_reply_recipients (tracking completed/replied leads)
        $whereArr = ["(arr.reply_status IN ('replied', 'completed', 'active') OR arr.reply_sent_at IS NOT NULL)"];
        $paramsArr = [];

        if ($accountId) {
            $whereArr[] = "arr.gmail_account_id = :acc";
            $paramsArr['acc'] = $accountId;
        }

        if ($search !== '') {
            $whereArr[] = "(arr.normalized_sender_email LIKE :search OR th.subject LIKE :search OR th.sender_name LIKE :search)";
            $paramsArr['search'] = '%' . $search . '%';
        }

        $whereArrSql = implode(' AND ', $whereArr);

        $sqlArr = "
            SELECT 
                arr.id as record_id,
                arr.normalized_sender_email as recipient_email,
                ga.gmail_email as sent_from_gmail,
                u.id as user_id,
                u.name as user_name,
                u.email as user_email,
                arr.reply_sequence_step,
                arr.reply_status,
                COALESCE(arr.reply_sent_at, arr.updated_at, arr.created_at) as sent_at,
                th.subject as thread_subject,
                th.sender_name as recipient_name,
                arr.first_thread_id as gmail_thread_id
            FROM auto_reply_recipients arr
            JOIN gmail_accounts ga ON arr.gmail_account_id = ga.id
            JOIN users u ON arr.user_id = u.id
            LEFT JOIN email_threads th ON (th.gmail_account_id = arr.gmail_account_id AND (th.gmail_thread_id = arr.first_thread_id OR th.sender_email = arr.normalized_sender_email))
            WHERE {$whereArrSql}
            ORDER BY arr.id DESC
        ";

        $recipients = Database::query($sqlArr, $paramsArr);

        // Merge & deduplicate by (recipient_email + sent_from_gmail + date)
        $exportedList = [];
        $seenKeys = [];

        foreach ($jobs as $j) {
            $payload = !empty($j['payload']) ? (is_array($j['payload']) ? $j['payload'] : json_decode($j['payload'], true)) : [];
            $recipEmail = $payload['recipient_email'] ?? $j['thread_sender_email'] ?? '';
            $recipName = $payload['recipient_name'] ?? $j['thread_sender_name'] ?? '';
            $subject = $payload['subject'] ?? $j['thread_subject'] ?? '(No Subject)';
            $step = $payload['reply_step'] ?? 1;

            if (empty($recipEmail)) {
                continue;
            }

            $dedupKey = strtolower(trim($recipEmail)) . '_' . ($j['sent_from_gmail'] ?? '') . '_' . substr($j['sent_at'] ?? '', 0, 10);
            $seenKeys[$dedupKey] = true;

            $exportedList[] = [
                'id' => 'JOB-' . $j['record_id'],
                'recipient_email' => $recipEmail,
                'recipient_name' => $recipName,
                'subject' => $subject,
                'sent_from_gmail' => $j['sent_from_gmail'] ?? '',
                'user_name' => $j['user_name'] ?? '',
                'user_email' => $j['user_email'] ?? '',
                'reply_step' => 'Step #' . $step,
                'status' => 'Sent / Completed',
                'sent_at' => $j['sent_at'] ?? '',
                'thread_id' => $j['gmail_thread_id'] ?? '',
            ];
        }

        foreach ($recipients as $r) {
            $recipEmail = $r['recipient_email'] ?? '';
            if (empty($recipEmail)) {
                continue;
            }

            $dedupKey = strtolower(trim($recipEmail)) . '_' . ($r['sent_from_gmail'] ?? '') . '_' . substr($r['sent_at'] ?? '', 0, 10);
            if (!empty($seenKeys[$dedupKey])) {
                continue;
            }
            $seenKeys[$dedupKey] = true;

            $exportedList[] = [
                'id' => 'REC-' . $r['record_id'],
                'recipient_email' => $recipEmail,
                'recipient_name' => $r['recipient_name'] ?? '',
                'subject' => $r['thread_subject'] ?? '(Auto-Reply)',
                'sent_from_gmail' => $r['sent_from_gmail'] ?? '',
                'user_name' => $r['user_name'] ?? '',
                'user_email' => $r['user_email'] ?? '',
                'reply_step' => 'Step #' . ($r['reply_sequence_step'] ?: 1),
                'status' => ucfirst($r['reply_status'] ?? 'Replied'),
                'sent_at' => $r['sent_at'] ?? '',
                'thread_id' => $r['gmail_thread_id'] ?? '',
            ];
        }

        $filename = "auto_replied_emails_list_" . date('Y-m-d_His') . ".csv";

        if (!headers_sent()) {
            header('Content-Type: text/csv; charset=utf-8');
            header("Content-Disposition: attachment; filename=\"{$filename}\"");
        }

        $output = fopen('php://output', 'w');
        fputcsv($output, [
            'Record ID',
            'Recipient Email',
            'Recipient Name',
            'Subject',
            'Sent From Gmail',
            'Account Owner Name',
            'Account Owner Email',
            'Sequence Step',
            'Status',
            'Auto-Replied At',
            'Gmail Thread ID',
        ], ',', '"', '\\');

        foreach ($exportedList as $item) {
            fputcsv($output, [
                $item['id'],
                $item['recipient_email'],
                $item['recipient_name'],
                $item['subject'],
                $item['sent_from_gmail'],
                $item['user_name'],
                $item['user_email'],
                $item['reply_step'],
                $item['status'],
                $item['sent_at'],
                $item['thread_id'],
            ], ',', '"', '\\');
        }

        fclose($output);
        if (defined('TESTING') || (getenv('APP_ENV') === 'testing') || (isset($_ENV['APP_ENV']) && $_ENV['APP_ENV'] === 'testing')) {
            return;
        }
        exit;
    }
}

