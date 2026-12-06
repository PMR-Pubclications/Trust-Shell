<?php
declare(strict_types=1);

/**
 * Trust-Shell Post-Onboarding Index Page (PHP)
 * - Defaults to department logo (resolved via department API / onboarding state)
 * - References department onboarding record & API/dispatcher configuration
 * - Enforces tier-based views: Administrators see everything; Field users see dispatch instructions
 * - Embeds Trust-Main stylesheet and includes (meta, header, sidebar, footer)
 */

final class TrustShellIndexUI
{
    public const STYLESHEET_URL    = 'https://github.com/PMR-Pubclications/Trust-Main/blob/main/asset%2Fcss%2Fstyle.css';
    public const META_URL          = 'https://github.com/PMR-Pubclications/Trust-Main/blob/main/includes%2Fmeta.php';
    public const HEADER_URL        = 'https://github.com/PMR-Pubclications/Trust-Main/blob/main/includes%2Fheader.php';
    public const SIDEBAR_URL       = 'https://github.com/PMR-Pubclications/Trust-Main/blob/main/includes%2Fsidebar.php';
    public const FOOTER_URL        = 'https://github.com/PMR-Pubclications/Trust-Main/blob/main/includes%2Ffooter.php';
    public const ONBOARDING_URL    = '/Trust-Shell/dept_head_onboarding.php';
    public const API_GENERATOR_URL = '/Trust-Shell/api_key_generator.php';

    public const TIER_ADMIN = 'administrator';
    public const TIER_FIELD = 'field';

    /** @var callable|null function(array $context): array */
    private $stateLoader;

    public function __construct(?callable $stateLoader = null)
    {
        $this->stateLoader = $stateLoader;
    }

    public static function h(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function normalizeTier(string $rawTier): string
    {
        $lower = strtolower(trim($rawTier));
        if (in_array($lower, ['admin', 'administrator', 'dept_head', 'department_head'], true)) {
            return self::TIER_ADMIN;
        }
        return self::TIER_FIELD;
    }

    /**
     * Derives a department logo endpoint from onboarding API data when available,
     * falling back to a clean placeholder/default badge when not yet provided.
     */
    public static function resolveDepartmentLogoUrl(array $onboarding): string
    {
        $explicitLogo = trim((string)($onboarding['department_logo_url'] ?? ''));
        if ($explicitLogo !== '') {
            return $explicitLogo;
        }

        $api = is_array($onboarding['api_and_dispatcher'] ?? null)
            ? $onboarding['api_and_dispatcher']
            : [];
        $deptEndpoint = trim((string)($api['department_endpoint'] ?? ''));
        $deptCode     = trim((string)($onboarding['department']['department_code'] ?? ''));

        if ($deptEndpoint !== '') {
            $base = rtrim($deptEndpoint, '/');
            $query = $deptCode !== '' ? ('?dept=' . rawurlencode($deptCode)) : '';
            return $base . '/logo' . $query;
        }

        return '';
    }

    public function buildViewModel(array $requestInput): array
    {
        $tier = self::normalizeTier((string)($requestInput['tier'] ?? self::TIER_FIELD));

        // Default post-onboarding baseline state; can be overridden by $stateLoader
        $onboarding = [
            'onboarding_completed' => true,
            'status'               => 'active_post_onboarding',
            'department_logo_url'  => '',
            'administrator_human'  => [
                'full_name'          => 'Unassigned Department Administrator',
                'title'              => 'Department Head',
                'email'              => '',
                'requested_handle'   => 'dept.admin',
                'liability_accepted' => false,
            ],
            'department'           => [
                'department_name' => 'Onboarded Department',
                'department_code' => 'DEPT-01',
                'parent_org_unit' => 'Trust-Shell Root',
            ],
            'api_and_dispatcher'   => [
                'api_configured_now'     => false,
                'enter_or_update_later'  => true,
                'department_api_key_set' => false,
                'department_endpoint'    => '',
                'dispatcher_api_key_set' => false,
                'dispatcher_endpoint'    => '',
            ],
            'subordinate_governance' => [
                'authority_tier'                 => 'Department Admin (Standard Employee Provisioning)',
                'default_employee_role'          => 'Field / Operations Specialist',
                'max_subordinate_seats'          => 25,
                'require_subordinate_approval'   => true,
                'allow_subordinate_deactivation' => true,
            ],
            'billing_and_bootloader' => [
                'bootloader_paid_annual_opt_in' => true,
                'annual_fee_usd'                => 200,
                'background_bitcoin_mining'     => false,
                'plaid_bank_link'               => [
                    'linked'             => false,
                    'institution'        => '',
                    'account_mask'       => '',
                    'payment_authorized' => false,
                ],
            ],
        ];

        $dispatchInstructions = [
            [
                'code'        => 'DSP-001',
                'priority'    => 'ACTIVE',
                'title'       => 'Primary Field Check-In & Channel Sync',
                'instruction' => 'Confirm unit status on assigned dispatch channel and acknowledge active briefing before departing staging.',
            ],
            [
                'code'        => 'DSP-002',
                'priority'    => 'STANDARD',
                'title'       => 'Evidence & Incident Log Routing',
                'instruction' => 'Record timestamps, location coordinates, and field observations directly to the department dispatch queue.',
            ],
        ];

        if ($this->stateLoader !== null) {
            $loaded = ($this->stateLoader)([
                'tier'  => $tier,
                'input' => $requestInput,
            ]);
            if (is_array($loaded)) {
                if (is_array($loaded['onboarding'] ?? null)) {
                    $onboarding = array_replace_recursive($onboarding, $loaded['onboarding']);
                }
                if (is_array($loaded['dispatch_instructions'] ?? null)) {
                    $dispatchInstructions = $loaded['dispatch_instructions'];
                }
            }
        }

        // Allow optional query/post dispatch override for quick testing or live dispatch feeds
        $customDispatch = trim((string)($requestInput['dispatch_note'] ?? ''));
        if ($customDispatch !== '') {
            array_unshift($dispatchInstructions, [
                'code'        => 'DSP-LIVE',
                'priority'    => 'PRIORITY',
                'title'       => 'Active Dispatch Directive',
                'instruction' => $customDispatch,
            ]);
        }

        $logoUrl = self::resolveDepartmentLogoUrl($onboarding);

        return [
            'tier'                  => $tier,
            'onboarding'            => $onboarding,
            'logo_url'              => $logoUrl,
            'dispatch_instructions' => $dispatchInstructions,
        ];
    }
}

$indexUi = new TrustShellIndexUI(stateLoader: null);

$mergedRequest = array_merge($_GET, $_POST);
if (isset($mergedRequest['switch_tier'])) {
    $mergedRequest['tier'] = (string)$mergedRequest['switch_tier'];
}

$view = $indexUi->buildViewModel($mergedRequest);
$isAdmin = ($view['tier'] === TrustShellIndexUI::TIER_ADMIN);
$onboarding = $view['onboarding'];
$deptName = (string)($onboarding['department']['department_name'] ?? 'Onboarded Department');
$deptCode = (string)($onboarding['department']['department_code'] ?? 'DEPT-01');
$logoUrl = (string)($view['logo_url'] ?? '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="trust-shell-meta" content="<?= TrustShellIndexUI::h(TrustShellIndexUI::META_URL) ?>">
  <meta name="trust-shell-header" content="<?= TrustShellIndexUI::h(TrustShellIndexUI::HEADER_URL) ?>">
  <meta name="trust-shell-sidebar" content="<?= TrustShellIndexUI::h(TrustShellIndexUI::SIDEBAR_URL) ?>">
  <meta name="trust-shell-footer" content="<?= TrustShellIndexUI::h(TrustShellIndexUI::FOOTER_URL) ?>">
  <meta name="trust-shell-stylesheet" content="<?= TrustShellIndexUI::h(TrustShellIndexUI::STYLESHEET_URL) ?>">
  <meta name="trust-shell-onboarding-ref" content="<?= TrustShellIndexUI::h(TrustShellIndexUI::ONBOARDING_URL) ?>">
  <link rel="stylesheet" href="<?= TrustShellIndexUI::h(TrustShellIndexUI::STYLESHEET_URL) ?>">
  <link rel="related" href="<?= TrustShellIndexUI::h(TrustShellIndexUI::META_URL) ?>" title="Trust-Main meta.php">
  <title>Trust-Shell — <?= TrustShellIndexUI::h($deptName) ?> Index</title>
  <style>
    body { font-family: system-ui, -apple-system, sans-serif; margin: 16px; background: #121417; color: #e6e9ef; }
    header.ts-header, footer.ts-footer { background: #1b1f24; border: 1px solid #2e343d; border-radius: 6px; padding: 10px 12px; margin-bottom: 12px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; }
    footer.ts-footer { margin-top: 12px; margin-bottom: 0; font-size: 12px; color: #b4bcc8; }
    aside.ts-sidebar { background: #1b1f24; border: 1px solid #2e343d; border-radius: 6px; padding: 14px; }
    .panel { background: #1b1f24; border: 1px solid #2e343d; border-radius: 6px; padding: 14px; margin-bottom: 12px; }
    .layout-split { display: grid; grid-template-columns: 240px 1fr; gap: 12px; }
    .grid-2 { display: grid; grid-template-columns: repeat(2, minmax(220px, 1fr)); gap: 12px; }
    .logo-stage { display: flex; flex-direction: column; align-items: center; justify-content: center; text-align: center; padding: 24px 16px; border: 1px dashed #3a414d; border-radius: 6px; background: #0f1215; }
    .logo-stage img { max-height: 140px; max-width: 260px; object-fit: contain; margin-bottom: 10px; }
    .logo-fallback { width: 96px; height: 96px; border-radius: 12px; background: #232933; border: 1px solid #3d4654; display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 20px; color: #8cc2f2; margin-bottom: 10px; }
    .dispatch-card { background: #0f1215; border: 1px solid #2e343d; border-left: 4px solid #3672a5; border-radius: 4px; padding: 12px; margin-top: 10px; }
    .badge { display: inline-block; font-size: 11px; font-weight: 700; padding: 2px 8px; border-radius: 999px; background: #263445; color: #9ecbf5; text-transform: uppercase; }
    .inc-link, .action-link { color: #8cc2f2; text-decoration: none; font-size: 13px; }
    .inc-link:hover, .action-link:hover { text-decoration: underline; }
    .row { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }
    .hint { font-size: 12px; color: #9ea8b6; margin-top: 4px; }
    button { background: #2b5b84; color: #fff; border: none; border-radius: 4px; padding: 7px 12px; cursor: pointer; font-weight: 600; font-size: 12px; }
    button:hover { background: #3672a5; }
    button.secondary { background: #2c313a; }
    input[type="text"] { background: #0f1215; color: #f0f3f8; border: 1px solid #3a414d; border-radius: 4px; padding: 6px 8px; }
    pre { background: #0f1215; border: 1px solid #2b3038; border-radius: 4px; padding: 10px; white-space: pre-wrap; margin: 8px 0 0; font-size: 12px; }
  </style>
</head>
<body data-stylesheet-url="<?= TrustShellIndexUI::h(TrustShellIndexUI::STYLESHEET_URL) ?>"
      data-meta-url="<?= TrustShellIndexUI::h(TrustShellIndexUI::META_URL) ?>"
      data-header-url="<?= TrustShellIndexUI::h(TrustShellIndexUI::HEADER_URL) ?>"
      data-sidebar-url="<?= TrustShellIndexUI::h(TrustShellIndexUI::SIDEBAR_URL) ?>"
      data-footer-url="<?= TrustShellIndexUI::h(TrustShellIndexUI::FOOTER_URL) ?>"
      data-onboarding-url="<?= TrustShellIndexUI::h(TrustShellIndexUI::ONBOARDING_URL) ?>"
      data-access-tier="<?= TrustShellIndexUI::h($view['tier']) ?>">

  <!-- Trust-Shell Header -->
  <header class="ts-header" id="trust-shell-header" data-include-url="<?= TrustShellIndexUI::h(TrustShellIndexUI::HEADER_URL) ?>">
    <div class="row">
      <strong>Trust-Shell — <?= TrustShellIndexUI::h($deptName) ?></strong>
      <span class="badge"><?= TrustShellIndexUI::h($isAdmin ? 'Administrator View' : 'Field View') ?></span>
    </div>
    <div class="row">
      <a class="inc-link" href="<?= TrustShellIndexUI::h(TrustShellIndexUI::STYLESHEET_URL) ?>">Stylesheet CSS</a>
      <a class="inc-link" href="<?= TrustShellIndexUI::h(TrustShellIndexUI::HEADER_URL) ?>">Header</a>
      <a class="inc-link" href="<?= TrustShellIndexUI::h(TrustShellIndexUI::META_URL) ?>">Meta</a>
      <?php if ($isAdmin): ?>
        <a class="inc-link" href="<?= TrustShellIndexUI::h(TrustShellIndexUI::ONBOARDING_URL) ?>">Onboarding</a>
      <?php endif; ?>
    </div>
  </header>

  <div class="layout-split">
    <!-- Trust-Shell Sidebar -->
    <aside class="ts-sidebar" id="trust-shell-sidebar" data-include-url="<?= TrustShellIndexUI::h(TrustShellIndexUI::SIDEBAR_URL) ?>">
      <div style="margin-bottom: 10px;">
        <a class="inc-link" href="<?= TrustShellIndexUI::h(TrustShellIndexUI::SIDEBAR_URL) ?>">Sidebar</a>
      </div>
      <div style="font-size: 13px; line-height: 1.5; color: #cbd2dc;">
        <strong>Active Tier</strong>
        <p style="margin: 6px 0 10px;">
          <?= $isAdmin
              ? 'Administrator — full department, onboarding, API/dispatcher, and billing visibility.'
              : 'Field — focused on department identity and active dispatch instructions.' ?>
        </p>

        <?php if ($isAdmin): ?>
          <hr style="border-color: #2e343d; margin: 10px 0;">
          <strong>Admin Controls</strong>
          <p style="margin-top: 6px;">
            <a class="action-link" href="<?= TrustShellIndexUI::h(TrustShellIndexUI::ONBOARDING_URL) ?>">
              Department Head Onboarding &rarr;
            </a>
          </p>
          <p style="margin-top: 6px;">
            <a class="action-link" href="<?= TrustShellIndexUI::h(TrustShellIndexUI::API_GENERATOR_URL) ?>">
              API &amp; Logo Endpoint Keys &rarr;
            </a>
          </p>
        <?php endif; ?>

        <hr style="border-color: #2e343d; margin: 10px 0;">
        <form method="post">
          <label for="switch_tier" style="display:block; font-size:11px; color:#9ea8b6; margin-bottom:4px;">
            Session Access Tier
          </label>
          <div class="row">
            <button type="submit" name="switch_tier" value="administrator" class="<?= $isAdmin ? '' : 'secondary' ?>">
              Administrator
            </button>
            <button type="submit" name="switch_tier" value="field" class="<?= !$isAdmin ? '' : 'secondary' ?>">
              Field
            </button>
          </div>
        </form>
      </div>
    </aside>

    <div>
      <!-- Default Post-Onboarding Department Logo Panel -->
      <div class="panel">
        <div class="logo-stage">
          <?php if ($logoUrl !== ''): ?>
            <img src="<?= TrustShellIndexUI::h($logoUrl) ?>"
                 alt="<?= TrustShellIndexUI::h($deptName) ?> Logo">
            <div><strong><?= TrustShellIndexUI::h($deptName) ?></strong> (<?= TrustShellIndexUI::h($deptCode) ?>)</div>
            <div class="hint">Logo resolved via department onboarding API: <?= TrustShellIndexUI::h($logoUrl) ?></div>
          <?php else: ?>
            <div class="logo-fallback"><?= TrustShellIndexUI::h(substr($deptCode !== '' ? $deptCode : 'TS', 0, 4)) ?></div>
            <div><strong><?= TrustShellIndexUI::h($deptName) ?></strong> (<?= TrustShellIndexUI::h($deptCode) ?>)</div>
            <div class="hint">
              Default post-onboarding logo state. Configure the department API endpoint in
              <a class="action-link" href="<?= TrustShellIndexUI::h(TrustShellIndexUI::ONBOARDING_URL) ?>">department onboarding</a>
              to serve the live department logo via API.
            </div>
          <?php endif; ?>
        </div>
      </div>

      <?php if (!$isAdmin): ?>
        <!-- FIELD VIEW: Only dispatch instructions -->
        <div class="panel">
          <h3 style="margin-top: 0;">Dispatch Instructions</h3>
          <div class="hint">Field access mode displays active dispatch directives for <?= TrustShellIndexUI::h($deptName) ?>.</div>

          <?php foreach ($view['dispatch_instructions'] as $item): ?>
            <div class="dispatch-card">
              <div class="row" style="justify-content: space-between;">
                <strong><?= TrustShellIndexUI::h((string)($item['title'] ?? 'Dispatch Directive')) ?></strong>
                <span class="badge"><?= TrustShellIndexUI::h((string)($item['priority'] ?? 'ACTIVE')) ?> — <?= TrustShellIndexUI::h((string)($item['code'] ?? 'DSP')) ?></span>
              </div>
              <p style="margin: 8px 0 0; font-size: 14px; line-height: 1.45;">
                <?= TrustShellIndexUI::h((string)($item['instruction'] ?? '')) ?>
              </p>
            </div>
          <?php endforeach; ?>
        </div>
      <?php else: ?>
        <!-- ADMINISTRATOR VIEW: Full onboarding, API/dispatcher, governance, billing, and dispatch visibility -->
        <div class="panel">
          <h3 style="margin-top: 0;">Onboarding Reference &amp; Named Administrator Liability</h3>
          <div class="grid-2">
            <div>
              <strong>Department:</strong> <?= TrustShellIndexUI::h($deptName) ?> (<?= TrustShellIndexUI::h($deptCode) ?>)<br>
              <strong>Parent Unit:</strong> <?= TrustShellIndexUI::h((string)($onboarding['department']['parent_org_unit'] ?? 'Trust-Shell Root')) ?><br>
              <strong>Onboarding Status:</strong> <?= TrustShellIndexUI::h((string)($onboarding['status'] ?? 'active_post_onboarding')) ?>
            </div>
            <div>
              <strong>Named Administrator:</strong> <?= TrustShellIndexUI::h((string)($onboarding['administrator_human']['full_name'] ?? '')) ?><br>
              <strong>Role:</strong> <?= TrustShellIndexUI::h((string)($onboarding['administrator_human']['title'] ?? '')) ?><br>
              <strong>Liability Accepted:</strong> <?= !empty($onboarding['administrator_human']['liability_accepted']) ? 'Yes' : 'Pending Verification' ?>
            </div>
          </div>
        </div>

        <div class="panel">
          <h3 style="margin-top: 0;">API &amp; Dispatcher Configuration</h3>
          <pre><?= TrustShellIndexUI::h((string)json_encode($onboarding['api_and_dispatcher'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) ?></pre>
        </div>

        <div class="panel">
          <h3 style="margin-top: 0;">Subordinate Governance &amp; Bootloader / Plaid Billing</h3>
          <div class="grid-2">
            <div>
              <strong>Subordinate Governance</strong>
              <pre><?= TrustShellIndexUI::h((string)json_encode($onboarding['subordinate_governance'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) ?></pre>
            </div>
            <div>
              <strong>Bootloader $200/yr Tier &amp; Plaid Link</strong>
              <pre><?= TrustShellIndexUI::h((string)json_encode($onboarding['billing_and_bootloader'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) ?></pre>
            </div>
          </div>
        </div>

        <div class="panel">
          <h3 style="margin-top: 0;">Dispatch Instructions &amp; Field Broadcast</h3>
          <form method="post" style="margin-bottom: 10px;">
            <div class="row">
              <input type="hidden" name="tier" value="administrator">
              <input type="text" name="dispatch_note" style="flex: 1; min-width: 240px;"
                     value="<?= TrustShellIndexUI::h((string)($mergedRequest['dispatch_note'] ?? '')) ?>"
                     placeholder="Post an immedi