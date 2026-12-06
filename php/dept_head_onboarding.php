<?php
declare(strict_types=1);

/**
 * Trust-Shell Department Head Administrative Onboarding (PHP)
 * - Generates new department corporate admin account + subordinate employee rules
 * - Link to API key generation + deferred or immediate API entry for two-way & dispatcher traffic
 * - Named administrator + legal/operational liability attestation
 * - Aligns with bootloader $200/year paid tier opt-in (no background Bitcoin mining) + Plaid bank link
 * - Includes meta tag, header, sidebar, footer, and stylesheet references for Trust-Shell
 */

final class TrustShellDeptHeadOnboarding
{
    public const STYLESHEET_URL     = 'https://github.com/PMR-Pubclications/Trust-Main/blob/main/asset%2Fcss%2Fstyle.css';
    public const META_URL           = 'https://github.com/PMR-Pubclications/Trust-Main/blob/main/includes%2Fmeta.php';
    public const HEADER_URL         = 'https://github.com/PMR-Pubclications/Trust-Main/blob/main/includes%2Fheader.php';
    public const SIDEBAR_URL        = 'https://github.com/PMR-Pubclications/Trust-Main/blob/main/includes%2Fsidebar.php';
    public const FOOTER_URL         = 'https://github.com/PMR-Pubclications/Trust-Main/blob/main/includes%2Ffooter.php';
    public const API_GENERATOR_URL  = '/Trust-Shell/api_key_generator.php';
    public const PLAID_CONNECT_URL  = '/Trust-Shell/plaid_bank_link.php';
    public const ANNUAL_TIER_USD    = 200;

    public const AUTHORITY_TIERS = [
        'Department Admin (Standard Employee Provisioning)',
        'Senior Division Lead (Employee + Sub-Team Provisioning)',
        'Restricted Provisional Admin (Pending Audit Sign-Off)',
    ];

    public const EMPLOYEE_DEFAULT_ROLES = [
        'Standard Staff',
        'Field / Operations Specialist',
        'Analyst / Researcher',
        'Read-Only / Observer',
    ];

    /** @var callable|null function(array $record): array */
    private $onSubmitHandler;

    public function __construct(?callable $onSubmitHandler = null)
    {
        $this->onSubmitHandler = $onSubmitHandler;
    }

    public static function h(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public function processSubmission(array $post): array
    {
        $adminName       = trim((string)($post['admin_name'] ?? ''));
        $adminTitle      = trim((string)($post['admin_title'] ?? ''));
        $adminEmail      = trim((string)($post['admin_email'] ?? ''));
        $requestedHandle = trim((string)($post['requested_handle'] ?? ''));

        $deptName        = trim((string)($post['department_name'] ?? ''));
        $deptCode        = strtoupper(trim((string)($post['department_code'] ?? '')));
        $parentOrgUnit   = trim((string)($post['parent_org_unit'] ?? ''));

        $deptApiKey      = trim((string)($post['dept_api_key'] ?? ''));
        $deptEndpoint    = trim((string)($post['dept_endpoint'] ?? ''));
        $dispatcherKey   = trim((string)($post['dispatcher_api_key'] ?? ''));
        $dispatcherRoute = trim((string)($post['dispatcher_endpoint'] ?? ''));
        $enterApiLater   = !empty($post['enter_api_later']);

        $authorityTier   = (string)($post['authority_tier'] ?? self::AUTHORITY_TIERS[0]);
        if (!in_array($authorityTier, self::AUTHORITY_TIERS, true)) {
            $authorityTier = self::AUTHORITY_TIERS[0];
        }
        $defaultEmpRole  = (string)($post['default_emp_role'] ?? self::EMPLOYEE_DEFAULT_ROLES[0]);
        if (!in_array($defaultEmpRole, self::EMPLOYEE_DEFAULT_ROLES, true)) {
            $defaultEmpRole = self::EMPLOYEE_DEFAULT_ROLES[0];
        }
        $maxSeats        = max(1, min(10000, (int)filter_var((string)($post['max_subordinate_seats'] ?? '25'), FILTER_SANITIZE_NUMBER_INT) ?: 25));
        $requireApproval = !empty($post['require_subordinate_approval']);
        $allowRevoke     = !empty($post['allow_subordinate_deactivation']);
        $provisionNotes  = trim((string)($post['provisioning_notes'] ?? ''));

        $paidAnnualOptIn = !empty($post['bootloader_paid_annual_opt_in']);
        $miningExempt    = $paidAnnualOptIn;

        $plaidInstitution = trim((string)($post['plaid_institution'] ?? ''));
        $plaidAccountMask = trim((string)($post['plaid_account_mask'] ?? ''));
        $plaidPublicToken = trim((string)($post['plaid_public_token'] ?? ''));
        $plaidAuthAgreed  = !empty($post['plaid_payment_auth']);

        $liabilityAgreed  = !empty($post['confirm_liability']);

        $errors = [];
        if ($adminName === '') {
            $errors[] = 'Named administrator full name is required.';
        }
        if ($adminTitle === '') {
            $errors[] = 'Administrator title/role is required.';
        }
        if ($adminEmail === '' || !filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'A valid administrator email address is required.';
        }
        if ($deptName === '') {
            $errors[] = 'Department name is required.';
        }
        if ($deptCode === '') {
            $errors[] = 'Department code is required.';
        }
        if (!$liabilityAgreed) {
            $errors[] = 'You must accept administrative and legal liability for this department and its subordinate accounts.';
        }
        if ($paidAnnualOptIn && (!$plaidAuthAgreed || ($plaidPublicToken === '' && $plaidInstitution === ''))) {
            $errors[] = 'Provide Plaid bank connection details and payment authorization for the $200/year paid tier.';
        }

        if (!empty($errors)) {
            return [
                'ok'     => false,
                'errors' => $errors,
            ];
        }

        $cleanHandle = $requestedHandle !== ''
            ? preg_replace('/[^a-zA-Z0-9._-]/', '', $requestedHandle)
            : strtolower(preg_replace('/[^a-zA-Z0-9]/', '.', $adminName));

        $apiConfigured = ($deptApiKey !== '' || $dispatcherKey !== '' || $deptEndpoint !== '' || $dispatcherRoute !== '');

        $record = [
            'account_type'         => 'trust_shell_department_head_admin',
            'status'               => 'submitted_for_provisioning',
            'submitted_at_utc'     => gmdate('c'),
            'administrator_human'  => [
                'full_name'        => $adminName,
                'title'            => $adminTitle,
                'email'            => $adminEmail,
                'requested_handle' => $cleanHandle,
                'liability_accepted' => true,
            ],
            'department'           => [
                'department_name' => $deptName,
                'department_code' => $deptCode,
                'parent_org_unit' => $parentOrgUnit !== '' ? $parentOrgUnit : 'Trust-Shell Root',
            ],
            'api_and_dispatcher'   => [
                'api_configured_now'     => $apiConfigured,
                'enter_or_update_later'  => $enterApiLater || !$apiConfigured,
                'department_api_key_set' => $deptApiKey !== '',
                'department_endpoint'    => $deptEndpoint,
                'dispatcher_api_key_set' => $dispatcherKey !== '',
                'dispatcher_endpoint'    => $dispatcherRoute,
                'department_api_key'     => $deptApiKey,
                'dispatcher_api_key'     => $dispatcherKey,
            ],
            'subordinate_governance' => [
                'authority_tier'                 => $authorityTier,
                'default_employee_role'          => $defaultEmpRole,
                'max_subordinate_seats'          => $maxSeats,
                'require_subordinate_approval'   => $requireApproval,
                'allow_subordinate_deactivation' => $allowRevoke,
                'provisioning_notes'             => $provisionNotes,
            ],
            'billing_and_bootloader' => [
                'bootloader_paid_annual_opt_in' => $paidAnnualOptIn,
                'annual_fee_usd'                => $paidAnnualOptIn ? self::ANNUAL_TIER_USD : 0,
                'background_bitcoin_mining'     => !$miningExempt,
                'plaid_bank_link'               => [
                    'linked'             => $plaidPublicToken !== '' || $plaidInstitution !== '',
                    'institution'        => $plaidInstitution,
                    'account_mask'       => $plaidAccountMask,
                    'public_token_set'   => $plaidPublicToken !== '',
                    'payment_authorized' => $plaidAuthAgreed,
                ],
            ],
        ];

        if ($this->onSubmitHandler !== null) {
            $handlerOut = ($this->onSubmitHandler)($record);
            if (is_array($handlerOut)) {
                $record = array_merge($record, $handlerOut);
            }
        }

        $previewRecord = $record;
        if (!empty($previewRecord['api_and_dispatcher']['department_api_key'])) {
            $previewRecord['api_and_dispatcher']['department_api_key'] = '***PROVIDED***';
        }
        if (!empty($previewRecord['api_and_dispatcher']['dispatcher_api_key'])) {
            $previewRecord['api_and_dispatcher']['dispatcher_api_key'] = '***PROVIDED***';
        }

        return [
            'ok'     => true,
            'record' => $previewRecord,
        ];
    }
}

$onboarding = new TrustShellDeptHeadOnboarding(onSubmitHandler: null);

$state = [
    'admin_name'                       => '',
    'admin_title'                      => '',
    'admin_email'                      => '',
    'requested_handle'                 => '',
    'department_name'                  => '',
    'department_code'                  => '',
    'parent_org_unit'                  => '',
    'dept_api_key'                     => '',
    'dept_endpoint'                    => '',
    'dispatcher_api_key'               => '',
    'dispatcher_endpoint'              => '',
    'enter_api_later'                  => true,
    'authority_tier'                   => TrustShellDeptHeadOnboarding::AUTHORITY_TIERS[0],
    'default_emp_role'                 => TrustShellDeptHeadOnboarding::EMPLOYEE_DEFAULT_ROLES[0],
    'max_subordinate_seats'            => '25',
    'require_subordinate_approval'     => true,
    'allow_subordinate_deactivation'   => true,
    'provisioning_notes'               => '',
    'bootloader_paid_annual_opt_in'    => true,
    'plaid_institution'                => '',
    'plaid_account_mask'               => '',
    'plaid_public_token'               => '',
    'plaid_payment_auth'               => false,
    'confirm_liability'                => false,
];

$result = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($state as $key => $val) {
        if (is_bool($val)) {
            $state[$key] = !empty($_POST[$key]);
        } else {
            $state[$key] = trim((string)($_POST[$key] ?? ''));
        }
    }
    if ($state['authority_tier'] === '') {
        $state['authority_tier'] = TrustShellDeptHeadOnboarding::AUTHORITY_TIERS[0];
    }
    if ($state['default_emp_role'] === '') {
        $state['default_emp_role'] = TrustShellDeptHeadOnboarding::EMPLOYEE_DEFAULT_ROLES[0];
    }
    if ($state['max_subordinate_seats'] === '') {
        $state['max_subordinate_seats'] = '25';
    }

    $result = $onboarding->processSubmission($_POST);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="trust-shell-meta" content="<?= TrustShellDeptHeadOnboarding::h(TrustShellDeptHeadOnboarding::META_URL) ?>">
  <meta name="trust-shell-header" content="<?= TrustShellDeptHeadOnboarding::h(TrustShellDeptHeadOnboarding::HEADER_URL) ?>">
  <meta name="trust-shell-sidebar" content="<?= TrustShellDeptHeadOnboarding::h(TrustShellDeptHeadOnboarding::SIDEBAR_URL) ?>">
  <meta name="trust-shell-footer" content="<?= TrustShellDeptHeadOnboarding::h(TrustShellDeptHeadOnboarding::FOOTER_URL) ?>">
  <meta name="trust-shell-stylesheet" content="<?= TrustShellDeptHeadOnboarding::h(TrustShellDeptHeadOnboarding::STYLESHEET_URL) ?>">
  <link rel="stylesheet" href="<?= TrustShellDeptHeadOnboarding::h(TrustShellDeptHeadOnboarding::STYLESHEET_URL) ?>">
  <link rel="related" href="<?= TrustShellDeptHeadOnboarding::h(TrustShellDeptHeadOnboarding::META_URL) ?>" title="Trust-Main meta.php">
  <title>Trust-Shell — Department Head Administrative Onboarding</title>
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
    input[type="text"], input[type="email"], input[type="number"], input[type="password"], select, textarea {
      width: 100%; box-sizing: border-box; background: #0f1215; color: #f0f3f8;
      border: 1px solid #3a414d; border-radius: 4px; padding: 7px 9px;
    }
    textarea { min-height: 78px; }
    .check-row { display: flex; align-items: flex-start; gap: 8px; margin-top: 8px; }
    .check-row label { margin: 0; font-size: 13px; color: #e6e9ef; }
    button { background: #2b5b84; color: #fff; border: none; border-radius: 4px; padding: 9px 16px; cursor: pointer; font-weight: 600; }
    button:hover { background: #3672a5; }
    pre { background: #0f1215; border: 1px solid #2b3038; border-radius: 4px; padding: 10px; white-space: pre-wrap; margin: 8px 0 0; }
    .error-list { margin: 0; padding-left: 18px; color: #ff9494; }
    .success-banner { color: #8ce0a8; font-weight: 600; }
    .inc-link, .action-link { color: #8cc2f2; text-decoration: none; font-size: 13px; }
    .inc-link:hover, .action-link:hover { text-decoration: underline; }
    .row { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }
    .hint { font-size: 12px; color: #9ea8b6; margin-top: 4px; }
  </style>
</head>
<body data-stylesheet-url="<?= TrustShellDeptHeadOnboarding::h(TrustShellDeptHeadOnboarding::STYLESHEET_URL) ?>"
      data-meta-url="<?= TrustShellDeptHeadOnboarding::h(TrustShellDeptHeadOnboarding::META_URL) ?>"
      data-header-url="<?= TrustShellDeptHeadOnboarding::h(TrustShellDeptHeadOnboarding::HEADER_URL) ?>"
      data-sidebar-url="<?= TrustShellDeptHeadOnboarding::h(TrustShellDeptHeadOnboarding::SIDEBAR_URL) ?>"
      data-footer-url="<?= TrustShellDeptHeadOnboarding::h(TrustShellDeptHeadOnboarding::FOOTER_URL) ?>">

  <!-- Trust-Shell Header -->
  <header class="ts-header" id="trust-shell-header" data-include-url="<?= TrustShellDeptHeadOnboarding::h(TrustShellDeptHeadOnboarding::HEADER_URL) ?>">
    <div>
      <strong>Trust-Shell — Department Head Administrative Onboarding</strong>
    </div>
    <div class="row">
      <a class="inc-link" href="<?= TrustShellDeptHeadOnboarding::h(TrustShellDeptHeadOnboarding::STYLESHEET_URL) ?>">Stylesheet CSS</a>
      <a class="inc-link" href="<?= TrustShellDeptHeadOnboarding::h(TrustShellDeptHeadOnboarding::HEADER_URL) ?>">Header</a>
      <a class="inc-link" href="<?= TrustShellDeptHeadOnboarding::h(TrustShellDeptHeadOnboarding::META_URL) ?>">Meta</a>
    </div>
  </header>

  <?php if (is_array($result) && empty($result['ok'])): ?>
    <div class="panel">
      <strong>Please resolve the following before submitting:</strong>
      <ul class="error-list">
        <?php foreach (($result['errors'] ?? []) as $err): ?>
          <li><?= TrustShellDeptHeadOnboarding::h((string)$err) ?></li>
        <?php endforeach; ?>
      </ul>
    </div>
  <?php endif; ?>

  <?php if (is_array($result) && !empty($result['ok'])): ?>
    <div class="panel">
      <div class="success-banner">
        Trust-Shell Department Head Onboarding Prepared
      </div>
      <pre><?= TrustShellDeptHeadOnboarding::h((string)json_encode($result['record'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) ?></pre>
    </div>
  <?php endif; ?>

  <div class="layout-split">
    <!-- Trust-Shell Sidebar -->
    <aside class="ts-sidebar" id="trust-shell-sidebar" data-include-url="<?= TrustShellDeptHeadOnboarding::h(TrustShellDeptHeadOnboarding::SIDEBAR_URL) ?>">
      <div style="margin-bottom: 10px;">
        <a class="inc-link" href="<?= TrustShellDeptHeadOnboarding::h(TrustShellDeptHeadOnboarding::SIDEBAR_URL) ?>">Sidebar</a>
      </div>
      <div style="font-size: 13px; line-height: 1.5; color: #cbd2dc;">
        <strong>Quick Tools</strong>
        <p style="margin-top: 6px;">
          <a class="action-link" href="<?= TrustShellDeptHeadOnboarding::h(TrustShellDeptHeadOnboarding::API_GENERATOR_URL) ?>" target="_blank" rel="noopener">
            Open API Key Generator &rarr;
          </a>
        </p>
        <p style="margin-top: 6px;">
          <a class="action-link" href="<?= TrustShellDeptHeadOnboarding::h(TrustShellDeptHeadOnboarding::PLAID_CONNECT_URL) ?>" target="_blank" rel="noopener">
            Open Plaid Bank Link &rarr;
          </a>
        </p>
        <hr style="border-color: #2e343d; margin: 10px 0;">
        <strong>Bootloader Tier</strong>
        <p style="margin-top: 6px;">
          Opting into the <strong>$200/year paid tier</strong> in the bootloader waives background Bitcoin mining on department hardware.
        </p>
      </div>
    </aside>

    <div>
      <form method="post">
        <div class="panel">
          <h3 style="margin-top: 0;">1. Department &amp; Named Administrator (Human Accountability &amp; Liability)</h3>
          <div class="grid-3">
            <div>
              <label for="department_name">Department Name *</label>
              <input type="text" id="department_name" name="department_name"
                     value="<?= TrustShellDeptHeadOnboarding::h($state['department_name']) ?>"
                     placeholder="e.g., Field Operations, Forensics">
            </div>
            <div>
              <label for="department_code">Department Code *</label>
              <input type="text" id="department_code" name="department_code"
                     value="<?= TrustShellDeptHeadOnboarding::h($state['department_code']) ?>"
                     placeholder="e.g., OPS-01">
            </div>
            <div>
              <label for="parent_org_unit">Parent Organization / Division</label>
              <input type="text" id="parent_org_unit" name="parent_org_unit"
                     value="<?= TrustShellDeptHeadOnboarding::h($state['parent_org_unit']) ?>"
                     placeholder="Default: Trust-Shell Root">
            </div>
          </div>

          <div class="grid-2" style="margin-top: 12px;">
            <div>
              <label for="admin_name">Named Administrator Full Name *</label>
              <input type="text" id="admin_name" name="admin_name"
                     value="<?= TrustShellDeptHeadOnboarding::h($state['admin_name']) ?>"
                     placeholder="Responsible department head full name">
            </div>
            <div>
              <label for="admin_title">Administrator Title / Role *</label>
              <input type="text" id="admin_title" name="admin_title"
                     value="<?= TrustShellDeptHeadOnboarding::h($state['admin_title']) ?>"
                     placeholder="e.g., Department Head, Division Director">
            </div>
            <div>
              <label for="admin_email">Administrator Email *</l