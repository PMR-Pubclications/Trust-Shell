<?php
declare(strict_types=1);

/**
 * Trust-Shell Employee Onboarding GUI (PHP)
 * - Enforces Administrator Invitation rule before employee onboarding can be submitted
 * - Onboards Firefighters, Officers, and Dispatched EMS Paramedics
 * - Captures explicit RFID or CAC Card badge identifier + credential type
 * - Separates HR/Payroll/Address data (routed back to Admin/HR, not retained in system)
 *   from In-System Operational Factors (Fingerprint, Facial Rec, Voiceprint, RFID/CAC Tap)
 * - Includes Trust-Main stylesheet & includes (meta, header, sidebar, footer) + inline CSS
 */

final class TrustShellEmployeeOnboardingUI
{
    public const STYLESHEET_URL  = 'https://github.com/PMR-Pubclications/Trust-Main/blob/main/asset%2Fcss%2Fstyle.css';
    public const META_URL        = 'https://github.com/PMR-Pubclications/Trust-Main/blob/main/includes%2Fmeta.php';
    public const HEADER_URL      = 'https://github.com/PMR-Pubclications/Trust-Main/blob/main/includes%2Fheader.php';
    public const SIDEBAR_URL     = 'https://github.com/PMR-Pubclications/Trust-Main/blob/main/includes%2Fsidebar.php';
    public const FOOTER_URL      = 'https://github.com/PMR-Pubclications/Trust-Main/blob/main/includes%2Ffooter.php';
    public const ONBOARDING_URL  = '/Trust-Shell/dept_head_onboarding.php';
    public const INDEX_URL       = '/Trust-Shell/index.php';

    public const RESPONDER_ROLES = [
        'Firefighter',
        'Officer',
        'Dispatched EMS Paramedic',
    ];

    public const CREDENTIAL_TYPES = [
        'RFID Badge',
        'CAC Card',
    ];

    /** @var callable|null function(string $inviteCode, string $deptCode, string $role): array */
    private $inviteValidator;

    /** @var callable|null function(array $hrPackage, array $systemRecord, array $inviteMeta): array */
    private $dispatchHandlers;

    public function __construct(?callable $inviteValidator = null, ?callable $dispatchHandlers = null)
    {
        $this->inviteValidator  = $inviteValidator;
        $this->dispatchHandlers = $dispatchHandlers;
    }

    public static function h(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Validates an administrator invitation.
     * By default, accepts non-empty invitation codes prefixed with "INV-" (or any
     * code when a custom $inviteValidator callback is supplied).
     */
    public function validateAdminInvite(string $inviteCode, string $deptCode, string $role): array
    {
        $cleanCode = strtoupper(trim($inviteCode));
        $cleanDept = strtoupper(trim($deptCode));

        if ($cleanCode === '') {
            return [
                'valid'  => false,
                'reason' => 'Administrator invitation code is required before accessing or submitting employee onboarding.',
            ];
        }

        if ($this->inviteValidator !== null) {
            $res = ($this->inviteValidator)($cleanCode, $cleanDept, $role);
            return [
                'valid'        => !empty($res['valid']),
                'reason'       => (string)($res['reason'] ?? 'Invitation rejected by administrator policy.'),
                'invite_code'  => $cleanCode,
                'invited_by'   => (string)($res['invited_by'] ?? 'Department Administrator'),
                'dept_code'    => $cleanDept !== '' ? $cleanDept : (string)($res['dept_code'] ?? 'UNASSIGNED'),
            ];
        }

        if (!str_starts_with($cleanCode, 'INV-')) {
            return [
                'valid'  => false,
                'reason' => 'Invitation code must be issued by an administrator (format INV-...).',
            ];
        }

        return [
            'valid'       => true,
            'reason'      => 'Administrator invitation verified.',
            'invite_code' => $cleanCode,
            'invited_by'  => 'Department Administrator',
            'dept_code'   => $cleanDept !== '' ? $cleanDept : 'UNASSIGNED',
        ];
    }

    public function processOnboarding(array $post): array
    {
        $responderRole = (string)($post['responder_role'] ?? self::RESPONDER_ROLES[0]);
        if (!in_array($responderRole, self::RESPONDER_ROLES, true)) {
            $responderRole = self::RESPONDER_ROLES[0];
        }

        $credentialType = (string)($post['credential_type'] ?? self::CREDENTIAL_TYPES[0]);
        if (!in_array($credentialType, self::CREDENTIAL_TYPES, true)) {
            $credentialType = self::CREDENTIAL_TYPES[0];
        }

        $inviteCode     = strtoupper(trim((string)($post['admin_invite_code'] ?? '')));
        $badgeNumber    = trim((string)($post['badge_number'] ?? ''));
        $deptCode       = strtoupper(trim((string)($post['department_code'] ?? '')));
        $unitAssignment = trim((string)($post['unit_assignment'] ?? ''));

        $inviteCheck = $this->validateAdminInvite($inviteCode, $deptCode, $responderRole);
        if (empty($inviteCheck['valid'])) {
            return [
                'ok'     => false,
                'errors' => [(string)$inviteCheck['reason']],
            ];
        }

        // HR / Administration Handoff fields (taken back to Admin/HR, NOT kept in system)
        $fullName       = trim((string)($post['full_name'] ?? ''));
        $homeAddress    = trim((string)($post['home_address'] ?? ''));
        $bankName       = trim((string)($post['bank_name'] ?? ''));
        $routingNumber  = trim((string)($post['routing_number'] ?? ''));
        $accountNumber  = trim((string)($post['account_number'] ?? ''));

        // In-System Operational Credential & Biometric fields (KEPT in system)
        $fingerprintRef = trim((string)($post['fingerprint_ref'] ?? ''));
        $fingerprintOk  = !empty($post['fingerprint_enrolled']) || $fingerprintRef !== '';

        $facialRecRef   = trim((string)($post['facial_rec_ref'] ?? ''));
        $facialRecOk    = !empty($post['facial_rec_enrolled']) || $facialRecRef !== '';

        $voiceprintRef  = trim((string)($post['voiceprint_ref'] ?? ''));
        $voiceprintOk   = !empty($post['voiceprint_enrolled']) || $voiceprintRef !== '';

        $credentialUid  = strtoupper(trim((string)($post['nfc_credential_uid'] ?? '')));
        $nfcTapOk       = !empty($post['nfc_tap_verified']) || $credentialUid !== '';

        $errors = [];
        if ($badgeNumber === '') {
            $errors[] = 'RFID or CAC card badge number/identifier is required.';
        }
        if ($fullName === '') {
            $errors[] = 'Employee full name is required for the HR/administration handoff packet.';
        }
        if ($homeAddress === '') {
            $errors[] = 'Employee address is required for the HR/administration handoff packet.';
        }
        if ($bankName === '' || $routingNumber === '' || $accountNumber === '') {
            $errors[] = 'Payroll banking information (bank, routing, and account) is required for the HR/administration handoff packet.';
        }
        if (!$fingerprintOk && !$facialRecOk && !$voiceprintOk && !$nfcTapOk) {
            $errors[] = 'Enroll or verify at least one in-system factor (fingerprint, facial rec, voiceprint, or RFID/CAC NFC tap).';
        }

        if (!empty($errors)) {
            return [
                'ok'     => false,
                'errors' => $errors,
            ];
        }

        $effectiveDept = $deptCode !== '' ? $deptCode : (string)($inviteCheck['dept_code'] ?? 'UNASSIGNED');

        // 1. HR / Administration Handoff Packet (routed back to Admin/HR; NOT retained in system)
        $hrHandoffPacket = [
            'disposition'     => 'route_to_dept_admin_hr_only',
            'retain_in_system'=> false,
            'admin_invite'    => $inviteCode,
            'credential_type' => $credentialType,
            'badge_number'    => $badgeNumber,
            'responder_role'  => $responderRole,
            'department_code' => $effectiveDept,
            'full_name'       => $fullName,
            'home_address'    => $homeAddress,
            'payroll_banking' => [
                'bank_name'      => $bankName,
                'routing_number' => $routingNumber,
                'account_number' => $accountNumber,
            ],
            'exported_at_utc' => gmdate('c'),
        ];

        // 2. In-System Operational Record (KEPT in Trust-Shell system)
        $systemOperationalRecord = [
            'disposition'     => 'retain_in_trust_shell_system',
            'retain_in_system'=> true,
            'admin_invite'    => $inviteCode,
            'credential_type' => $credentialType,
            'badge_number'    => $badgeNumber,
            'responder_role'  => $responderRole,
            'department_code' => $effectiveDept,
            'unit_assignment' => $unitAssignment,
            'biometrics_and_credential' => [
                'fingerprint' => [
                    'enrolled'     => $fingerprintOk,
                    'template_ref' => $fingerprintRef !== '' ? $fingerprintRef : ($fingerprintOk ? 'FP-' . $badgeNumber : ''),
                ],
                'facial_recognition' => [
                    'enrolled'     => $facialRecOk,
                    'template_ref' => $facialRecRef !== '' ? $facialRecRef : ($facialRecOk ? 'FACE-' . $badgeNumber : ''),
                ],
                'voiceprint' => [
                    'enrolled'     => $voiceprintOk,
                    'template_ref' => $voiceprintRef !== '' ? $voiceprintRef : ($voiceprintOk ? 'VOICE-' . $badgeNumber : ''),
                ],
                'rfid_or_cac_nfc_tap' => [
                    'credential_type' => $credentialType,
                    'badge_number'    => $badgeNumber,
                    'verified'        => $nfcTapOk,
                    'credential_uid'  => $credentialUid,
                ],
            ],
            'enrolled_at_utc' => gmdate('c'),
        ];

        if ($this->dispatchHandlers !== null) {
            $out = ($this->dispatchHandlers)($hrHandoffPacket, $systemOperationalRecord, $inviteCheck);
            if (is_array($out)) {
                if (is_array($out['hr_handoff'] ?? null)) {
                    $hrHandoffPacket = array_merge($hrHandoffPacket, $out['hr_handoff']);
                }
                if (is_array($out['system_record'] ?? null)) {
                    $systemOperationalRecord = array_merge($systemOperationalRecord, $out['system_record']);
                }
            }
        }

        $hrPreview = $hrHandoffPacket;
        $acctDigits = preg_replace('/\D/', '', $accountNumber) ?? '';
        $last4 = $acctDigits !== '' ? substr($acctDigits, -4) : 'XXXX';
        $hrPreview['payroll_banking'] = [
            'bank_name'      => $bankName,
            'routing_number' => $routingNumber !== '' ? '•••••••••' : '',
            'account_number' => '••••' . $last4,
            'note'           => 'Sent to Admin/HR handoff; not stored in Trust-Shell system.',
        ];

        return [
            'ok'            => true,
            'hr_handoff'    => $hrPreview,
            'system_record' => $systemOperationalRecord,
        ];
    }
}

$empUi = new TrustShellEmployeeOnboardingUI(inviteValidator: null, dispatchHandlers: null);

$queryInvite = strtoupper(trim((string)($_GET['invite'] ?? '')));

$state = [
    'admin_invite_code'   => $queryInvite,
    'responder_role'      => TrustShellEmployeeOnboardingUI::RESPONDER_ROLES[0],
    'credential_type'     => TrustShellEmployeeOnboardingUI::CREDENTIAL_TYPES[0],
    'badge_number'        => '',
    'department_code'     => '',
    'unit_assignment'     => '',
    'full_name'           => '',
    'home_address'        => '',
    'bank_name'           => '',
    'routing_number'      => '',
    'account_number'      => '',
    'fingerprint_enrolled'=> false,
    'fingerprint_ref'     => '',
    'facial_rec_enrolled' => false,
    'facial_rec_ref'      => '',
    'voiceprint_enrolled' => false,
    'voiceprint_ref'      => '',
    'nfc_tap_verified'    => false,
    'nfc_credential_uid'  => '',
];

$generatedInvite = null;
$result = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['generate_admin_invite'])) {
        $genDept = strtoupper(trim((string)($_POST['invite_dept_code'] ?? 'DEPT-01')));
        if ($genDept === '') {
            $genDept = 'DEPT-01';
        }
        $generatedInvite = 'INV-' . $genDept . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
        $state['admin_invite_code'] = $generatedInvite;
        $state['department_code']   = $genDept;
    } else {
        $boolFields = [
            'fingerprint_enrolled',
            'facial_rec_enrolled',
            'voiceprint_enrolled',
            'nfc_tap_verified',
        ];
        foreach ($state as $key => $val) {
            if (in_array($key, $boolFields, true)) {
                $state[$key] = !empty($_POST[$key]);
            } else {
                $state[$key] = trim((string)($_POST[$key] ?? ''));
            }
        }
        if ($state['responder_role'] === '') {
            $state['responder_role'] = TrustShellEmployeeOnboardingUI::RESPONDER_ROLES[0];
        }
        if ($state['credential_type'] === '') {
            $state['credential_type'] = TrustShellEmployeeOnboardingUI::CREDENTIAL_TYPES[0];
        }
        $result = $empUi->processOnboarding($_POST);
    }
}

$activeInviteStatus = $empUi->validateAdminInvite(
    $state['admin_invite_code'],
    $state['department_code'],
    $state['responder_role']
);
$hasValidInvite = !empty($activeInviteStatus['valid']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="trust-shell-meta" content="<?= TrustShellEmployeeOnboardingUI::h(TrustShellEmployeeOnboardingUI::META_URL) ?>">
  <meta name="trust-shell-header" content="<?= TrustShellEmployeeOnboardingUI::h(TrustShellEmployeeOnboardingUI::HEADER_URL) ?>">
  <meta name="trust-shell-sidebar" content="<?= TrustShellEmployeeOnboardingUI::h(TrustShellEmployeeOnboardingUI::SIDEBAR_URL) ?>">
  <meta name="trust-shell-footer" content="<?= TrustShellEmployeeOnboardingUI::h(TrustShellEmployeeOnboardingUI::FOOTER_URL) ?>">
  <meta name="trust-shell-stylesheet" content="<?= TrustShellEmployeeOnboardingUI::h(TrustShellEmployeeOnboardingUI::STYLESHEET_URL) ?>">
  <link rel="stylesheet" href="<?= TrustShellEmployeeOnboardingUI::h(TrustShellEmployeeOnboardingUI::STYLESHEET_URL) ?>">
  <link rel="related" href="<?= TrustShellEmployeeOnboardingUI::h(TrustShellEmployeeOnboardingUI::META_URL) ?>" title="Trust-Main meta.php">
  <title>Trust-Shell — Responder &amp; Employee Onboarding</title>
  <style>
    body { font-family: system-ui, -apple-system, sans-serif; margin: 16px; background: #121417; color: #e6e9ef; }
    header.ts-header, footer.ts-footer { background: #1b1f24; border: 1px solid #2e343d; border-radius: 6px; padding: 10px 12px; margin-bottom: 12px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; }
    footer.ts-footer { margin-top: 12px; margin-bottom: 0; font-size: 12px; color: #b4bcc8; }
    aside.ts-sidebar { background: #1b1f24; border: 1px solid #2e343d; border-radius: 6px; padding: 14px; }
    .panel { background: #1b1f24; border: 1px solid #2e343d; border-radius: 6px; padding: 14px; margin-bottom: 12px; }
    .grid-2 { display: grid; grid-template-columns: repeat(2, minmax(220px, 1fr)); gap: 12px; }
    .grid-3 { display: grid; grid-template-columns: repeat(3, minmax(180px, 1fr)); gap: 12px; }
    .layout-split { display: grid; grid-template-columns: 240px 1fr; gap: 12px; }
    label { display: block; font-size: 12px; color: #b4bcc8; margin-bottom: 4px; }
    input[type="text"], input[type="password"], select {
      width: 100%; box-sizing: border-box; background: #0f1215; color: #f0f3f8;
      border: 1px solid #3a414d; border-radius: 4px; padding: 7px 9px;
    }
    .factor-box { background: #0f1215; border: 1px solid #2e343d; border-radius: 6px; padding: 10px; }
    .check-row { display: flex; align-items: center; gap: 8px; margin-bottom: 8px; }
    .check-row label { margin: 0; font-size: 13px; color: #e6e9ef; font-weight: 600; }
    button { background: #2b5b84; color: #fff; border: none; border-radius: 4px; padding: 9px 16px; cursor: pointer; font-weight: 600; }
    button:hover { background: #3672a5; }
    button[disabled] { opacity: 0.5; cursor: not-allowed; }
    pre { background: #0f1215; border: 1px solid #2b3038; border-radius: 4px; padding: 10px; white-space: pre-wrap; margin: 8px 0 0; font-size: 12px; }
    .error-list { margin: 0; padding-left: 18px; color: #ff9494; }
    .success-banner { color: #8ce0a8; font-weight: 600; }
    .inc-link, .action-link { color: #8cc2f2; text-decoration: none; font-size: 13px; }
    .inc-link:hover, .action-link:hover { text-decoration: underline; }
    .row { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }
    .hint { font-size: 12px; color: #9ea8b6; margin-top: 4px; }
    .tag-hr { display: inline-block; font-size: 11px; font-weight: 700; padding: 2px 8px; border-radius: 4px; background: #3a2b22; color: #f5be8c; }
    .tag-sys { display: inline-block; font-size: 11px; font-weight: 700; padding: 2px 8px; border-radius: 4px; background: #1e352b; color: #8ce0a8; }
    .tag-inv { display: inline-block; font-size: 11px; font-weight: 700; padding: 2px 8px; border-radius: 4px; background: #263445; color: #9ecbf5; }
  </style>
</head>
<body data-stylesheet-url="<?= TrustShellEmployeeOnboardingUI::h(TrustShellEmployeeOnboardingUI::STYLESHEET_URL) ?>"
      data-meta-url="<?= TrustShellEmployeeOnboardingUI::h(TrustShellEmployeeOnboardingUI::META_URL) ?>"
      data-header-url="<?= TrustShellEmployeeOnboardingUI::h(TrustShellEmployeeOnboardingUI::HEADER_URL) ?>"
      data-sidebar-url="<?= TrustShellEmployeeOnboardingUI::h(TrustShellEmployeeOnboardingUI::SIDEBAR_URL) ?>"
      data-footer-url="<?= TrustShellEmployeeOnboardingUI::h(TrustShellEmployeeOnboardingUI::FOOTER_URL) ?>">

  <!-- Trust-Shell Header -->
  <header class="ts-header" id="trust-shell-header" data-include-url="<?= TrustShellEmployeeOnboardingUI::h(TrustShellEmployeeOnboardingUI::HEADER_URL) ?>">
    <div>
      <strong>Trust-Shell — Employee &amp; Responder Onboarding</strong>
    </div>
    <div class="row">
      <a class="inc-link" href="<?= TrustShellEmployeeOnboardingUI::h(TrustShellEmployeeOnboardingUI::STYLESHEET_URL) ?>">Stylesheet CSS</a>
      <a class="inc-link" href="<?= TrustShellEmployeeOnboardingUI::h(TrustShellEmployeeOnboardingUI::HEADER_URL) ?>">Header</a>
      <a class="inc-link" href="<?= TrustShellEmployeeOnboardingUI::h(TrustShellEmployeeOnboardingUI::META_URL) ?>">Meta</a>
    </div>
  </header>

  <?php if ($generatedInvite !== null): ?>
    <div class="panel">
      <span class="tag-inv">ADMIN INVITATION ISSUED</span>
      <p style="margin: 8px 0 0;">
        Invitation code generated: <strong><?= TrustShellEmployeeOnboardingUI::h($generatedInvite) ?></strong>.
        Send this code (or link with <code>?invite=<?= TrustShellEmployeeOnboardingUI::h(rawurlencode($generatedInvite)) ?></code>) to the employee so they can complete onboarding.
      </p>
    </div>
  <?php endif; ?>

  <?php if (is_array($result) && empty($result['ok'])): ?>
    <div class="panel">
      <strong>Please resolve the following before submitting:</strong>
      <ul class="error-list">
        <?php foreach (($result['errors'] ?? []) as $err): ?>
          <li><?= TrustShellEmployeeOnboardingUI::h((string)$err) ?></li>
        <?php endforeach; ?>
      </ul>
    </div>
  <?php endif; ?>

  <?php if (is_array($result) && !empty($result['ok'])): ?>
    <div class="panel">
      <div class="success-banner">
        Employee Onboarding Processed — HR Packet Separated from In-System Credential Record
      </div>
      <div class="grid-2" style="margin-top: 8px;">
        <div>
          <span class="tag-hr">HR / ADMIN HANDOFF (NOT KEPT IN SYSTEM)</span>
          <pre><?= Tru