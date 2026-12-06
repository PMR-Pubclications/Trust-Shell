<?php
declare(strict_types=1);

/**
 * Trust-Shell Dedicated Administrator Portal (PHP)
 * - Enforces post-sign-in administrator credential matching before showing portal tools
 * - Separate from one-time department head onboarding (which should be deleted once done)
 * - Includes:
 *   1) Dispatch input for sending calls to Primary Units, Specific Units, or Entire Unit Group Chat
 *   2) Employee onboarding invitation sender (code + ?invite= link for employee_onboarding.php)
 *   3) Direct link to watch payroll
 * - Embeds Trust-Main stylesheet & includes (meta, header, sidebar, footer) + inline CSS
 */

final class TrustShellAdminPortalUI
{
    public const STYLESHEET_URL          = 'https://github.com/PMR-Pubclications/Trust-Main/blob/main/asset%2Fcss%2Fstyle.css';
    public const META_URL                = 'https://github.com/PMR-Pubclications/Trust-Main/blob/main/includes%2Fmeta.php';
    public const HEADER_URL              = 'https://github.com/PMR-Pubclications/Trust-Main/blob/main/includes%2Fheader.php';
    public const SIDEBAR_URL             = 'https://github.com/PMR-Pubclications/Trust-Main/blob/main/includes%2Fsidebar.php';
    public const FOOTER_URL              = 'https://github.com/PMR-Pubclications/Trust-Main/blob/main/includes%2Ffooter.php';
    public const INDEX_URL               = '/Trust-Shell/index.php?tier=administrator';
    public const EMPLOYEE_ONBOARDING_URL = '/Trust-Shell/employee_onboarding.php';
    public const PAYROLL_WATCH_URL       = '/Trust-Shell/payroll_watch.php';
    public const RETIRED_ONBOARDING_FILE = 'Trust-Shell/dept_head_onboarding.php';

    public const RESPONDER_ROLES = [
        'Firefighter',
        'Officer',
        'Dispatched EMS Paramedic',
    ];

    public const CREDENTIAL_TYPES = [
        'RFID Badge',
        'CAC Card',
    ];

    public const DISPATCH_TARGETS = [
        'primary_units'   => 'Primary Units',
        'specific_units'  => 'Specific Units',
        'unit_group_chat' => 'Entire Unit Group Chat',
    ];

    /** @var callable|null function(array $invitePayload, array $verifiedAdmin): array */
    private $inviteSenderCallback;

    /** @var callable|null function(array $dispatchPayload, array $verifiedAdmin): array */
    private $dispatchSenderCallback;

    public function __construct(
        ?callable $inviteSenderCallback = null,
        ?callable $dispatchSenderCallback = null
    ) {
        $this->inviteSenderCallback   = $inviteSenderCallback;
        $this->dispatchSenderCallback = $dispatchSenderCallback;
    }

    public static function h(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Verifies that the user is signed in and that their post-sign-in credentials
     * match the authorized administrator record.
     *
     * Expected $signedInSession keys:
     *   - signed_in (bool)
     *   - role / access_tier (string) -> must normalize to 'administrator'
     *   - admin_id (string)
     *   - admin_name (string)
     *   - department_code (string)
     *   - credential_token (string)
     *
     * Expected $authorizedAdmin keys:
     *   - admin_id (string)
     *   - admin_name (string)
     *   - department_code (string)
     *   - credential_token (string)
     */
    public static function verifyAdministratorSession(array $signedInSession, array $authorizedAdmin): array
    {
        $isSignedIn = !empty($signedInSession['signed_in']);
        if (!$isSignedIn) {
            return [
                'authorized' => false,
                'reason'     => 'Sign-in is required before accessing the Administrator Portal.',
            ];
        }

        $rawTier = strtolower(trim((string)($signedInSession['role'] ?? $signedInSession['access_tier'] ?? '')));
        if (!in_array($rawTier, ['admin', 'administrator', 'dept_head', 'department_head'], true)) {
            return [
                'authorized' => false,
                'reason'     => 'Signed-in account does not hold the Administrator role.',
            ];
        }

        $sessionAdminId   = trim((string)($signedInSession['admin_id'] ?? ''));
        $expectedAdminId  = trim((string)($authorizedAdmin['admin_id'] ?? ''));
        $sessionDept      = strtoupper(trim((string)($signedInSession['department_code'] ?? '')));
        $expectedDept     = strtoupper(trim((string)($authorizedAdmin['department_code'] ?? '')));
        $sessionToken     = (string)($signedInSession['credential_token'] ?? '');
        $expectedToken    = (string)($authorizedAdmin['credential_token'] ?? '');

        if (
            $sessionAdminId === '' ||
            $expectedAdminId === '' ||
            !hash_equals($expectedAdminId, $sessionAdminId)
        ) {
            return [
                'authorized' => false,
                'reason'     => 'Signed-in administrator ID does not match the authorized department administrator.',
            ];
        }

        if (
            $sessionDept === '' ||
            $expectedDept === '' ||
            !hash_equals($expectedDept, $sessionDept)
        ) {
            return [
                'authorized' => false,
                'reason'     => 'Signed-in department code does not match the authorized administrator department.',
            ];
        }

        if (
            $sessionToken === '' ||
            $expectedToken === '' ||
            !hash_equals($expectedToken, $sessionToken)
        ) {
            return [
                'authorized' => false,
                'reason'     => 'Signed-in administrator credentials do not match the verified administrator record.',
            ];
        }

        $verifiedName = trim((string)($signedInSession['admin_name'] ?? ''));
        if ($verifiedName === '') {
            $verifiedName = trim((string)($authorizedAdmin['admin_name'] ?? 'Department Administrator'));
        }

        return [
            'authorized'      => true,
            'reason'          => 'Administrator credentials verified after sign-in.',
            'admin_id'        => $sessionAdminId,
            'admin_name'      => $verifiedName,
            'department_code' => $sessionDept,
        ];
    }

    public function issueEmployeeInvite(
        string $deptCode,
        string $adminName,
        string $recipientLabel,
        string $responderRole,
        string $credentialType,
        array $verifiedAdmin,
        string $baseUrl = self::EMPLOYEE_ONBOARDING_URL
    ): array {
        $cleanDept = strtoupper(trim($deptCode));
        if ($cleanDept === '') {
            $cleanDept = (string)($verifiedAdmin['department_code'] ?? 'DEPT-01');
        }

        $cleanAdmin     = trim($adminName) !== ''
            ? trim($adminName)
            : (string)($verifiedAdmin['admin_name'] ?? 'Department Administrator');
        $cleanRecipient = trim($recipientLabel) !== '' ? trim($recipientLabel) : 'Invited Employee';
        $cleanRole      = in_array($responderRole, self::RESPONDER_ROLES, true)
            ? $responderRole
            : self::RESPONDER_ROLES[0];
        $cleanCred      = in_array($credentialType, self::CREDENTIAL_TYPES, true)
            ? $credentialType
            : self::CREDENTIAL_TYPES[0];

        $code = 'INV-' . $cleanDept . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
        $sep = str_contains($baseUrl, '?') ? '&' : '?';
        $inviteUrl = $baseUrl . $sep . 'invite=' . rawurlencode($code);

        $inviteRecord = [
            'status'              => 'issued_by_verified_administrator',
            'invite_code'         => $code,
            'employee_invite_url' => $inviteUrl,
            'issued_by_admin'     => $cleanAdmin,
            'verified_admin_id'   => (string)($verifiedAdmin['admin_id'] ?? ''),
            'department_code'     => $cleanDept,
            'recipient_label'     => $cleanRecipient,
            'allowed_role'        => $cleanRole,
            'expected_credential' => $cleanCred,
            'issued_at_utc'       => gmdate('c'),
        ];

        if ($this->inviteSenderCallback !== null) {
            $custom = ($this->inviteSenderCallback)($inviteRecord, $verifiedAdmin);
            if (is_array($custom)) {
                $inviteRecord = array_merge($inviteRecord, $custom);
            }
        }

        return $inviteRecord;
    }

    public function sendDispatch(
        string $deptCode,
        string $targetMode,
        string $specificUnitsRaw,
        string $message,
        string $senderName,
        array $verifiedAdmin
    ): array {
        $cleanDept = strtoupper(trim($deptCode));
        if ($cleanDept === '') {
            $cleanDept = (string)($verifiedAdmin['department_code'] ?? 'DEPT-01');
        }

        $mode = array_key_exists($targetMode, self::DISPATCH_TARGETS)
            ? $targetMode
            : 'primary_units';

        $unitsList = [];
        if ($mode === 'specific_units') {
            foreach (explode(',', $specificUnitsRaw) as $part) {
                $u = strtoupper(trim($part));
                if ($u !== '') {
                    $unitsList[] = $u;
                }
            }
        }

        $payload = [
            'channel_type'      => $mode === 'unit_group_chat' ? 'unit_group_chat' : 'dispatch_call',
            'target_mode'       => $mode,
            'target_label'      => self::DISPATCH_TARGETS[$mode],
            'specific_units'    => $unitsList,
            'department_code'   => $cleanDept,
            'sent_by'           => trim($senderName) !== ''
                ? trim($senderName)
                : (string)($verifiedAdmin['admin_name'] ?? 'Department Administrator'),
            'verified_admin_id' => (string)($verifiedAdmin['admin_id'] ?? ''),
            'message'           => trim($message),
            'sent_at_utc'       => gmdate('c'),
        ];

        if ($this->dispatchSenderCallback !== null) {
            $custom = ($this->dispatchSenderCallback)($payload, $verifiedAdmin);
            if (is_array($custom)) {
                $payload = array_merge($payload, $custom);
            }
        }

        return $payload;
    }
}

$portalUi = new TrustShellAdminPortalUI(
    inviteSenderCallback: null,
    dispatchSenderCallback: null
);

// Replace with your post-sign-in session state and stored administrator credential record
$signedInSession = is_array($_SESSION['trust_shell_auth'] ?? null)
    ? $_SESSION['trust_shell_auth']
    : [];

$authorizedAdmin = is_array($GLOBALS['trust_shell_authorized_admin'] ?? null)
    ? $GLOBALS['trust_shell_authorized_admin']
    : [];

$authCheck = TrustShellAdminPortalUI::verifyAdministratorSession($signedInSession, $authorizedAdmin);
$isVerifiedAdmin = !empty($authCheck['authorized']);

$deptCode       = strtoupper(trim((string)($_POST['dept_code'] ?? ($authCheck['department_code'] ?? 'DEPT-01'))));
$adminName      = trim((string)($_POST['admin_name'] ?? ($authCheck['admin_name'] ?? '')));
$recipientLabel = trim((string)($_POST['recipient_label'] ?? ''));
$responderRole  = (string)($_POST['responder_role'] ?? TrustShellAdminPortalUI::RESPONDER_ROLES[0]);
$credentialType = (string)($_POST['credential_type'] ?? TrustShellAdminPortalUI::CREDENTIAL_TYPES[0]);

$dispatchTarget = (string)($_POST['dispatch_target'] ?? 'primary_units');
$specificUnits  = trim((string)($_POST['specific_units'] ?? ''));
$dispatchText   = trim((string)($_POST['dispatch_message'] ?? ''));

$issuedInvite  = null;
$sentDispatch  = null;
$portalErrors  = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$isVerifiedAdmin) {
        $portalErrors[] = (string)($authCheck['reason'] ?? 'Administrator credentials required.');
    } else {
        if (isset($_POST['issue_invite'])) {
            if ($deptCode === '') {
                $portalErrors[] = 'Department code is required before issuing an employee onboarding invitation.';
            } else {
                $issuedInvite = $portalUi->issueEmployeeInvite(
                    $deptCode,
                    $adminName,
                    $recipientLabel,
                    $responderRole,
                    $credentialType,
                    $authCheck
                );
            }
        }

        if (isset($_POST['send_dispatch_or_chat'])) {
            if ($dispatchText === '') {
                $portalErrors[] = 'Enter a dispatch call or group chat message before sending.';
            } elseif ($dispatchTarget === 'specific_units' && $specificUnits === '') {
                $portalErrors[] = 'Enter at least one specific unit identifier when targeting Specific Units.';
            } else {
                $sentDispatch = $portalUi->sendDispatch(
                    $deptCode,
                    $dispatchTarget,
                    $specificUnits,
                    $dispatchText,
                    $adminName,
                    $authCheck
                );
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="trust-shell-meta" content="<?= TrustShellAdminPortalUI::h(TrustShellAdminPortalUI::META_URL) ?>">
  <meta name="trust-shell-header" content="<?= TrustShellAdminPortalUI::h(TrustShellAdminPortalUI::HEADER_URL) ?>">
  <meta name="trust-shell-sidebar" content="<?= TrustShellAdminPortalUI::h(TrustShellAdminPortalUI::SIDEBAR_URL) ?>">
  <meta name="trust-shell-footer" content="<?= TrustShellAdminPortalUI::h(TrustShellAdminPortalUI::FOOTER_URL) ?>">
  <meta name="trust-shell-stylesheet" content="<?= TrustShellAdminPortalUI::h(TrustShellAdminPortalUI::STYLESHEET_URL) ?>">
  <meta name="trust-shell-portal-role" content="administrator">
  <link rel="stylesheet" href="<?= TrustShellAdminPortalUI::h(TrustShellAdminPortalUI::STYLESHEET_URL) ?>">
  <link rel="related" href="<?= TrustShellAdminPortalUI::h(TrustShellAdminPortalUI::META_URL) ?>" title="Trust-Main meta.php">
  <title>Trust-Shell — Administrator Portal</title>
  <style>
    body { font-family: system-ui, -apple-system, sans-serif; margin: 16px; background: #121417; color: #e6e9ef; }
    header.ts-header, footer.ts-footer { background: #1b1f24; border: 1px solid #2e343d; border-radius: 6px; padding: 10px 12px; margin-bottom: 12px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; }
    footer.ts-footer { margin-top: 12px; margin-bottom: 0; font-size: 12px; color: #b4bcc8; }
    aside.ts-sidebar { background: #1b1f24; border: 1px solid #2e343d; border-radius: 6px; padding: 14px; }
    .panel { background: #1b1f24; border: 1px solid #2e343d; border-radius: 6px; padding: 14px; margin-bottom: 12px; }
    .layout-split { display: grid; grid-template-columns: 240px 1fr; gap: 12px; }
    .grid-2 { display: grid; grid-template-columns: repeat(2, minmax(220px, 1fr)); gap: 12px; }
    label { display: block; font-size: 12px; color: #b4bcc8; margin-bottom: 4px; }
    input[type="text"], select, textarea {
      width: 100%; box-sizing: border-box; background: #0f1215; color: #f0f3f8;
      border: 1px solid #3a414d; border-radius: 4px; padding: 7px 9px; font-family: inherit;
    }
    textarea { min-height: 76px; }
    button { background: #2b5b84; color: #fff; border: none; border-radius: 4px; padding: 9px 16px; cursor: pointer; font-weight: 600; }
    button:hover { background: #3672a5; }
    pre { background: #0f1215; border: 1px solid #2b3038; border-radius: 4px; padding: 10px; white-space: pre-wrap; margin: 8px 0 0; font-size: 12px; }
    .inc-link, .action-link { color: #8cc2f2; text-decoration: none; font-size: 13px; }
    .inc-link:hover, .action-link:hover { text-decoration: underline; }
    .row { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }
    .hint { font-size: 12px; color: #9ea8b6; margin-top: 4px; }
    .error-list { margin: 0; padding-left: 18px; color: #ff9494; }
    .ok-text { color: #8ce0a8; font-weight: 600; }
  </style>
</head>
<body data-stylesheet-url="<?= TrustShellAdminPortalUI::h(TrustShellAdminPortalUI::STYLESHEET_URL) ?>"
      data-meta-url="<?= TrustShellAdminPortalUI::h(TrustShellAdminPortalUI::META_URL) ?>"
      data-header-url="<?= TrustShellAdminPortalUI::h(TrustShellAdminPortalUI::HEADER_URL) ?>"
      data-sidebar-url="<?= TrustShellAdminPortalUI::h(TrustShellAdminPortalUI::SIDEBAR_URL) ?>"
      data-footer-url="<?= TrustShellAdminPortalUI::h(TrustShellAdminPortalUI::FOOTER_URL) ?>"
      data-portal-tier="administrator"
      data-admin-authorized="<?= $isVerifiedAdmin ? 'true' : 'false' ?>">

  <!-- Trust-Shell Header Landmark -->
  <header class="ts-header" id="trust-shell-header" data-include-url="<?= TrustShellAdminPortalUI::h(TrustShellAdminPortalUI::HEADER_URL) ?>">
    <div><strong>Trust-Shell — Administrator Portal</strong></div>
    <div class="row">
      <?php if ($isVerifiedAdmin): ?>
        <a class="inc-link" href="<?= TrustShellAdminPortalUI::h(TrustShellAdminPortalUI::PAYROLL_WATCH_URL) ?>">Watch Payroll</a>
      <?php endif; ?>
      <a class="inc-link" href="<?= TrustShellAdminPortalUI::h(TrustShellAdminPortalUI::STYLESHEET_URL) ?>">Stylesheet CSS</a>
      <a class="inc-link" href="<?= TrustShellAdminPortalUI::h(TrustShellAdminPortalUI::HEADER_URL) ?>">Header</a>
      <a class="inc-link" href="<?= TrustShellAdminPortalUI::h(TrustShellAdminPortalUI::META_URL) ?>">Meta</a>
    </div>
  </header>

  <div class="layout-split">
    <!-- Trust-Shell Sidebar Landmark -->
    <aside class="ts-sidebar" id="trust-shell-sidebar" data-include-url="<?= TrustShellAdminPortalUI::h(TrustShellAdminPortalUI::SIDEBAR_URL) ?>">
      <div style="margin-bottom: 10px;">
        <a class="inc-link" href="<?= TrustShellAdminPortalUI::h(TrustShellAdminPortalUI::SIDEBAR_URL) ?>">Sidebar</a>
      </div>
      <div style="font-size: 13px; line-height: 1.5; color: #cbd2dc;">
        <strong>Administrator Access Status</strong>
        <p style="margin: 6px 0;">
          <?= $isVerifiedAdmin
              ? 'Verified Administrator: ' . TrustShellAdminPortalUI::h((string)$authCheck['admin_name']) . ' (' . TrustShellAdminPortalUI::h((string)$authCheck['department_code']) . ')'
              : 'Access Restricted: Matching administrator credentials after sign-in are required.' ?>
        </p>
        <?php if ($isVerifiedAdmin): ?>
          <hr style="border-color: #2e343d; margin: 10px 0;">
          <a class="action-link" href="<?= TrustShellAdminPortalUI::h(TrustShellAdminPortalUI::PAYROLL_WATCH_URL) ?>">Watch Payroll &rarr;</a><br>
          <a class="action-link" href="<?= TrustShellAdminPortalUI::h(TrustShellAdminPortalUI::INDEX_URL) ?>">Department Index (Admin View) &rarr;</a><br>
          <a class="action-link" href="<?= TrustShellAdminPortalUI::h(TrustShellAdminPortalUI::EMPLOYEE_ONBOARDING_URL) ?>">Employee Onboarding Form &rarr;</a>
        <?php endif; ?>
      </div>
    </aside>

    <div>
      <?php if (!empty($portalErrors)): ?>
        <div class="panel">
          <strong>Please resolve the following:</strong>
          <ul class="error-list">
            <?php foreach ($portalErrors as $err): ?>
              <li><?= TrustShellAdminPortalUI::h((string)$err) ?></li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>

      <?php if (!$isVerifiedAdmin): ?>
        <div class="panel">
          <h3 style="margin-top: 0;">Administrator Sign-In &amp; Credential Check Required</h3>
          <p style="margin: 6px 0 0; font-size: 14px; line-height: 1.5;">
            <?= TrustShellAdminPortalUI::h((string)($authCheck['reason'] ?? 'Only a signed-in administrator with matching credentials can view this portal.')) ?>
          </p>
        </div>
      <?php else: ?>
        <?php if (is_array($sentDispatch)): ?>
          <div class="panel">
            <p class="ok-text" style="margin: 0 0 6px;">
              Dispatch / Group Chat Sent — <?= TrustShellAdminPortalUI::h((string)$sentDispatch['target_label']) ?>
            </p>
            <pre><?= TrustShellAdminPortalUI::h((string)json_encode($sentDispatch, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) ?></pre>
          </div>
        <?php endif; ?>

        <?php if (is_array($issuedInvite)): ?>
          <div class="panel">
            <p class="ok-text" style="margin: 0 0 6px;">Employee Invitation Generated</p>
            <p style="margin: 4px 0;">
              Invitation Code: <strong><?= TrustShellAdminPortalUI::h((string)$issuedInvite['invite_code']) ?></strong><br>
              Employee Onboarding Link: <strong><?= TrustShellAdminPortalUI::h((string)$issuedInvite['employee_invite_url']) ?></strong>
            </p>
            <pre><?= TrustShellAdminPortalUI::h((string)json_encode($issuedInvite, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) ?></pre>
          </div>
        <?php endif; ?>

        <!-- Section 1: Dispatch Input, Targeted Unit Calls & Entire Unit Group Chat -->
        <div class="panel">
          <h3 style="margin-top: 0;">1. Dispatch Calls &amp; Unit Group Chat</h3>
          <div class="hint">
            Send a dispatch call to Primary Units or Specific Units, or post to the Entire Unit Group Chat.
          </div>
          <form method="post" style="margin-top: 12px;">
            <input type="hidden" name="dept_code" value="<?= TrustShellAdminPortalUI::h($deptCode) ?>">
            <input type="hidden" name="admin_name" value="<?= TrustShellAdminPortalUI::h($adminName) ?>">
            <div class="grid-2">
              <div>
                <label for="dispatch_target">Recipient Target</label>
                <select id="dispatch_target" name="dispatch_target">
                  <?php foreach (TrustShellAdminPortalUI::DISPATCH_TARGETS as $val => $label): ?>
                    <option value="<?= TrustShellAdminPortalUI::h($val) ?>"
                      <?= $dispatchTarget === $val ? 'selected' : '' ?>>
                      <?= TrustShellAdminPortalUI::h($label) ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div>
                <label for="specific_units">Specific Units (Comma-Separated, When Using Specific Units)</label>
                <input type="text" id="specific_units" name="specific_units"
                       value="<?= TrustShellAdminPortalUI::h($specificUnits) ?>"
                       placeholder="e.g., ENG-12, MED-88, UNIT-4">
              </div>
            </div>
            <div style="margin-top: 12px;">
              <label for="dispatch_message">Dispatch Call or Unit Group Chat Message *</label>
              <textarea id="dispatch_message" name="dispatch_message"
                        placeholder="Enter dispatch instructions, callout details, or unit group chat message..."><?= TrustShellAdminPortalUI::h($dispatchText) ?></textarea>
            </div>
            <div style="margin-top: 12px;">
              <button type="submit" name="send_dispatch_or_chat" value="1">Send Dispatch / Unit Message</button>
            </div>
          </form>
        </div>

        <!-- Section 2: Send Employee Onboarding Invitation -->
        <div class="panel">
          <h3 style="margin-top: 0;">2. Send Employee Onboarding Invitation</h3>
          <div class="hint">
            Issue an invitation code and onboarding link for an employee to fill out the employee onboarding form.
          </div>
          <form method="post" style="margin-top: 12px;">
            <div class="grid-2">
              <div>
                <label for="dept_code">Department Code *</label>
                <input type="text" id="dept_code" name="dept_code"
                       value="<?= TrustShellAdminPortalUI::h($deptCode) ?>"
                       placeholder="e.g., FIRE-01, POL-02, EMS-03">
              </div>
              <div>
                <label for="admin_name">Administrator Name</label>
                <input type="text" id="admin_name" name="admin_name"
                       value="<?= TrustShellAdminPortalUI::h($adminName) ?>"
                       placeholder="Named department administrator">
              </div>
              <div>
                <label for="recipient_label">Employee / Recipient Label</label>
                <input type="text" id="recipient_label" name="recipient_label"
                       value="<?= TrustShellAdminPortalUI::h($recipientLabel) ?>"
                       placeholder="e.g., Incoming Firefighter or Medic">
              </div>
              <div>
                <label for="responder_role">Responder Role</label>
                <select id="responder_role" name="responder_role">
                  <?php foreach (TrustShellAdminPortalUI::RESPONDER_ROLES as $role): ?>
                    <option value="<?= TrustShellAdminPortalUI::h($role) ?>"
                      <?= $responderRole === $role ? 'selected' : '' ?>>
                      <?= TrustShellAdminPortalUI::h($role) ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div>
                <label for="credential_type">Badge Credential Type (RFID or CAC Card)</label>
                <select id="credential_type" name="credential_type">
                  <?php foreach (TrustShellAdminPortalUI::CREDENTIAL_TYPES as $cred): ?>
                    <option value="<?= TrustShellAdminPortalUI::h($cred) ?>"
                      <?= $credentialType === $cred ? 'selected' : '' ?>>
                      <?= TrustShellAdminPortalUI::h($cred) ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>
            </div>
            <div style="margin-top: 14px;">
              <button type="submit" name="issue_invite" value="1">Send Employee Invitation</button>
            </div>
          </form>
        </div>

        <!-- Section 3: Payroll Watch Link & Initial Onboarding Retirement Note -->
        <div class="panel">
          <h3 style="margin-top: 0;">3. Watch Payroll &amp; Onboarding Retirement Status</h3>
          <p style="margin: 6px 0 10px; font-size: 14px; line-height: 1.5;">
            Open <a class="action-link" href="<?= TrustShellAdminPortalUI::h(TrustShellAdminPortalUI::PAYROLL_WATCH_URL) ?>">Watch Payroll</a>
            to monitor department payroll status. Initial department head setup
            (<code><?= TrustShellAdminPortalUI::h(TrustShellAdminPortalUI::RETIRED_ONBOARDING_FILE) ?></code>)
            is intended to be removed once onboarding is finished so it is not seen again.
          </p>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <!-- Trust-Shell Footer Landmark -->
  <footer class="ts-footer" id="trust-shell-footer" data-include-url="<?= TrustShellAdminPortalUI::h(TrustShellAdminPortalUI::FOOTER_URL) ?>">
    <span>Trust-Shell Browser — Administrator Portal</span>
    <a class="inc-link" href="<?= TrustShellAdminPortalUI::h(TrustShellAdminPortalUI::FOOTER_URL) ?>">Footer</a>
  </footer>
</body>
</html>
