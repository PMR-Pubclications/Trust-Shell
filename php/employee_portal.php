<?php
declare(strict_types=1);

/**
 * Trust-Shell Post-Onboarding Employee Portal (PHP)
 * - For already-onboarded Firefighters, Officers, and Dispatched EMS Paramedics
 * - Restricts access based on:
 *     1) Employee security level (e.g., 1 = Standard Field, 2 = Tactical/Incident, 3 = Command/Restricted)
 *     2) How the employee signed in (sign-in method, RFID/CAC tap status, and biometric verification)
 * - Embeds Trust-Main stylesheet & includes (meta, header, sidebar, footer) + inline CSS
 */

final class TrustShellEmployeePortalUI
{
    public const STYLESHEET_URL  = 'https://github.com/PMR-Pubclications/Trust-Main/blob/main/asset%2Fcss%2Fstyle.css';
    public const META_URL        = 'https://github.com/PMR-Pubclications/Trust-Main/blob/main/includes%2Fmeta.php';
    public const HEADER_URL      = 'https://github.com/PMR-Pubclications/Trust-Main/blob/main/includes%2Fheader.php';
    public const SIDEBAR_URL     = 'https://github.com/PMR-Pubclications/Trust-Main/blob/main/includes%2Fsidebar.php';
    public const FOOTER_URL      = 'https://github.com/PMR-Pubclications/Trust-Main/blob/main/includes%2Ffooter.php';
    public const INDEX_URL       = '/Trust-Shell/index.php?tier=field';
    public const ONBOARDING_URL  = '/Trust-Shell/employee_onboarding.php';

    public const SIGNIN_METHODS = [
        'rfid_cac_biometric' => 'RFID / CAC NFC Tap + Biometric',
        'rfid_cac_tap'       => 'RFID / CAC NFC Tap Only',
        'biometric_only'     => 'Biometric Verification Only',
        'standard_login'     => 'Standard Credential Login',
    ];

    /** @var callable|null function(array $session, array $onboardedRecord): array */
    private $policyEvaluator;

    public function __construct(?callable $policyEvaluator = null)
    {
        $this->policyEvaluator = $policyEvaluator;
    }

    public static function h(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Evaluates sign-in validity, sign-in assurance strength, and security level
     * against the employee's onboarded operational record.
     */
    public function evaluateAccess(array $session, array $onboardedRecord): array
    {
        if (empty($session['signed_in'])) {
            return [
                'allowed'          => false,
                'reason'           => 'Sign-in is required to open the Employee Portal.',
                'security_level'   => 0,
                'signin_method'    => 'none',
                'signin_label'     => 'Not Signed In',
                'assurance_rank'   => 0,
                'badge_number'     => '',
                'credential_type'  => '',
                'responder_role'   => '',
                'department_code'  => '',
                'unit_assignment'  => '',
            ];
        }

        $sessionBadge = trim((string)($session['badge_number'] ?? ''));
        $recordBadge  = trim((string)($onboardedRecord['badge_number'] ?? ''));

        if ($sessionBadge === '' || $recordBadge === '' || !hash_equals($recordBadge, $sessionBadge)) {
            return [
                'allowed'          => false,
                'reason'           => 'Signed-in badge number does not match an onboarded employee record.',
                'security_level'   => 0,
                'signin_method'    => (string)($session['signin_method'] ?? 'standard_login'),
                'signin_label'     => self::SIGNIN_METHODS[(string)($session['signin_method'] ?? 'standard_login')] ?? 'Standard Credential Login',
                'assurance_rank'   => 0,
                'badge_number'     => $sessionBadge,
                'credential_type'  => (string)($onboardedRecord['credential_type'] ?? ''),
                'responder_role'   => (string)($onboardedRecord['responder_role'] ?? ''),
                'department_code'  => (string)($onboardedRecord['department_code'] ?? ''),
                'unit_assignment'  => (string)($onboardedRecord['unit_assignment'] ?? ''),
            ];
        }

        $method = (string)($session['signin_method'] ?? 'standard_login');
        if (!array_key_exists($method, self::SIGNIN_METHODS)) {
            $method = 'standard_login';
        }

        $tapVerified       = !empty($session['rfid_cac_tap_verified']);
        $biometricVerified = !empty($session['biometric_verified']);

        // Determine effective sign-in assurance rank (1 = low/standard, 2 = single factor tap/bio, 3 = tap + biometric)
        $assuranceRank = 1;
        if ($method === 'rfid_cac_biometric' && $tapVerified && $biometricVerified) {
            $assuranceRank = 3;
        } elseif (($method === 'rfid_cac_tap' && $tapVerified) || ($method === 'biometric_only' && $biometricVerified)) {
            $assuranceRank = 2;
        } elseif ($tapVerified || $biometricVerified) {
            $assuranceRank = 2;
        }

        $securityLevel = (int)($onboardedRecord['security_level'] ?? 1);
        if ($securityLevel < 1) {
            $securityLevel = 1;
        } elseif ($securityLevel > 3) {
            $securityLevel = 3;
        }

        $decision = [
            'allowed'          => true,
            'reason'           => 'Onboarded employee verified with active security level and sign-in method.',
            'security_level'   => $securityLevel,
            'signin_method'    => $method,
            'signin_label'     => self::SIGNIN_METHODS[$method],
            'assurance_rank'   => $assuranceRank,
            'tap_verified'     => $tapVerified,
            'biometric_verified' => $biometricVerified,
            'badge_number'     => $recordBadge,
            'credential_type'  => (string)($onboardedRecord['credential_type'] ?? 'RFID Badge'),
            'responder_role'   => (string)($onboardedRecord['responder_role'] ?? 'Firefighter'),
            'department_code'  => (string)($onboardedRecord['department_code'] ?? 'DEPT-01'),
            'unit_assignment'  => (string)($onboardedRecord['unit_assignment'] ?? 'Unassigned'),
        ];

        if ($this->policyEvaluator !== null) {
            $override = ($this->policyEvaluator)($session, $onboardedRecord);
            if (is_array($override)) {
                $decision = array_merge($decision, $override);
            }
        }

        return $decision;
    }

    public static function canAccessModule(array $access, int $requiredSecurityLevel, int $requiredAssuranceRank): bool
    {
        if (empty($access['allowed'])) {
            return false;
        }
        return ((int)($access['security_level'] ?? 0) >= $requiredSecurityLevel)
            && ((int)($access['assurance_rank'] ?? 0) >= $requiredAssuranceRank);
    }
}

$portalUi = new TrustShellEmployeePortalUI(policyEvaluator: null);

// Replace with your session and onboarded operational store lookup
$session = is_array($_SESSION['trust_shell_employee_session'] ?? null)
    ? $_SESSION['trust_shell_employee_session']
    : [];

$onboardedRecord = is_array($GLOBALS['trust_shell_onboarded_employee'] ?? null)
    ? $GLOBALS['trust_shell_onboarded_employee']
    : [];

$dispatchFeed = is_array($GLOBALS['trust_shell_employee_dispatch'] ?? null)
    ? $GLOBALS['trust_shell_employee_dispatch']
    : [
        [
            'id'             => 'DISP-101',
            'min_level'      => 1,
            'min_assurance'  => 1,
            'title'          => 'Standard Field Check-In',
            'detail'         => 'Monitor assigned unit frequency and confirm readiness at station or staging.',
        ],
        [
            'id'             => 'DISP-204',
            'min_level'      => 2,
            'min_assurance'  => 2,
            'title'          => 'Tactical & Incident Routing',
            'detail'         => 'Proceed to designated sector staging and verify incident channel assignment.',
        ],
        [
            'id'             => 'DISP-309',
            'min_level'      => 3,
            'min_assurance'  => 3,
            'title'          => 'Command / Restricted Operational Directive',
            'detail'         => 'Restricted command coordination instructions for high-clearance personnel.',
        ],
    ];

$access = $portalUi->evaluateAccess($session, $onboardedRecord);
$canViewDispatch     = TrustShellEmployeePortalUI::canAccessModule($access, 1, 1);
$canViewTacticalFeed = TrustShellEmployeePortalUI::canAccessModule($access, 2, 2);
$canViewCommandFeed  = TrustShellEmployeePortalUI::canAccessModule($access, 3, 3);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="trust-shell-meta" content="<?= TrustShellEmployeePortalUI::h(TrustShellEmployeePortalUI::META_URL) ?>">
  <meta name="trust-shell-header" content="<?= TrustShellEmployeePortalUI::h(TrustShellEmployeePortalUI::HEADER_URL) ?>">
  <meta name="trust-shell-sidebar" content="<?= TrustShellEmployeePortalUI::h(TrustShellEmployeePortalUI::SIDEBAR_URL) ?>">
  <meta name="trust-shell-footer" content="<?= TrustShellEmployeePortalUI::h(TrustShellEmployeePortalUI::FOOTER_URL) ?>">
  <meta name="trust-shell-stylesheet" content="<?= TrustShellEmployeePortalUI::h(TrustShellEmployeePortalUI::STYLESHEET_URL) ?>">
  <meta name="trust-shell-portal-role" content="employee">
  <link rel="stylesheet" href="<?= TrustShellEmployeePortalUI::h(TrustShellEmployeePortalUI::STYLESHEET_URL) ?>">
  <link rel="related" href="<?= TrustShellEmployeePortalUI::h(TrustShellEmployeePortalUI::META_URL) ?>" title="Trust-Main meta.php">
  <title>Trust-Shell — Employee Portal</title>
  <style>
    body { font-family: system-ui, -apple-system, sans-serif; margin: 16px; background: #121417; color: #e6e9ef; }
    header.ts-header, footer.ts-footer { background: #1b1f24; border: 1px solid #2e343d; border-radius: 6px; padding: 10px 12px; margin-bottom: 12px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; }
    footer.ts-footer { margin-top: 12px; margin-bottom: 0; font-size: 12px; color: #b4bcc8; }
    aside.ts-sidebar { background: #1b1f24; border: 1px solid #2e343d; border-radius: 6px; padding: 14px; }
    .panel { background: #1b1f24; border: 1px solid #2e343d; border-radius: 6px; padding: 14px; margin-bottom: 12px; }
    .layout-split { display: grid; grid-template-columns: 240px 1fr; gap: 12px; }
    .card { background: #0f1215; border: 1px solid #2e343d; border-radius: 4px; padding: 12px; margin-top: 10px; }
    .inc-link, .action-link { color: #8cc2f2; text-decoration: none; font-size: 13px; }
    .inc-link:hover, .action-link:hover { text-decoration: underline; }
    .row { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }
    .hint { font-size: 12px; color: #9ea8b6; margin-top: 4px; }
    .restricted-text { color: #f5be8c; font-weight: 600; }
    .error-text { color: #ff9494; font-weight: 600; }
  </style>
</head>
<body data-stylesheet-url="<?= TrustShellEmployeePortalUI::h(TrustShellEmployeePortalUI::STYLESHEET_URL) ?>"
      data-meta-url="<?= TrustShellEmployeePortalUI::h(TrustShellEmployeePortalUI::META_URL) ?>"
      data-header-url="<?= TrustShellEmployeePortalUI::h(TrustShellEmployeePortalUI::HEADER_URL) ?>"
      data-sidebar-url="<?= TrustShellEmployeePortalUI::h(TrustShellEmployeePortalUI::SIDEBAR_URL) ?>"
      data-footer-url="<?= TrustShellEmployeePortalUI::h(TrustShellEmployeePortalUI::FOOTER_URL) ?>"
      data-portal-tier="employee"
      data-security-level="<?= (int)$access['security_level'] ?>"
      data-signin-method="<?= TrustShellEmployeePortalUI::h((string)$access['signin_method']) ?>">

  <!-- Trust-Shell Header Landmark -->
  <header class="ts-header" id="trust-shell-header" data-include-url="<?= TrustShellEmployeePortalUI::h(TrustShellEmployeePortalUI::HEADER_URL) ?>">
    <div><strong>Trust-Shell — Employee Portal</strong></div>
    <div class="row">
      <a class="inc-link" href="<?= TrustShellEmployeePortalUI::h(TrustShellEmployeePortalUI::STYLESHEET_URL) ?>">Stylesheet CSS</a>
      <a class="inc-link" href="<?= TrustShellEmployeePortalUI::h(TrustShellEmployeePortalUI::HEADER_URL) ?>">Header</a>
      <a class="inc-link" href="<?= TrustShellEmployeePortalUI::h(TrustShellEmployeePortalUI::META_URL) ?>">Meta</a>
    </div>
  </header>

  <div class="layout-split">
    <!-- Trust-Shell Sidebar Landmark -->
    <aside class="ts-sidebar" id="trust-shell-sidebar" data-include-url="<?= TrustShellEmployeePortalUI::h(TrustShellEmployeePortalUI::SIDEBAR_URL) ?>">
      <div style="margin-bottom: 10px;">
        <a class="inc-link" href="<?= TrustShellEmployeePortalUI::h(TrustShellEmployeePortalUI::SIDEBAR_URL) ?>">Sidebar</a>
      </div>
      <div style="font-size: 13px; line-height: 1.5; color: #cbd2dc;">
        <strong>Session &amp; Clearance</strong>
        <?php if (!empty($access['allowed'])): ?>
          <p style="margin: 6px 0;">
            Role: <strong><?= TrustShellEmployeePortalUI::h((string)$access['responder_role']) ?></strong><br>
            Badge (<?= TrustShellEmployeePortalUI::h((string)$access['credential_type']) ?>): <strong><?= TrustShellEmployeePortalUI::h((string)$access['badge_number']) ?></strong><br>
            Department: <strong><?= TrustShellEmployeePortalUI::h((string)$access['department_code']) ?></strong><br>
            Security Level: <strong>Level <?= (int)$access['security_level'] ?></strong><br>
            Sign-In Method: <strong><?= TrustShellEmployeePortalUI::h((string)$access['signin_label']) ?></strong>
          </p>
        <?php else: ?>
          <p class="error-text" style="margin: 6px 0;">
            <?= TrustShellEmployeePortalUI::h((string)$access['reason']) ?>
          </p>
        <?php endif; ?>
        <hr style="border-color: #2e343d; margin: 10px 0;">
        <a class="action-link" href="<?= TrustShellEmployeePortalUI::h(TrustShellEmployeePortalUI::INDEX_URL) ?>">Department Index &rarr;</a><br>
        <a class="action-link" href="<?= TrustShellEmployeePortalUI::h(TrustShellEmployeePortalUI::ONBOARDING_URL) ?>">Employee Onboarding &rarr;</a>
      </div>
    </aside>

    <div>
      <?php if (empty($access['allowed'])): ?>
        <div class="panel">
          <h3 style="margin-top: 0;">Employee Portal Access Blocked</h3>
          <p class="error-text" style="margin: 6px 0 0; font-size: 14px; line-height: 1.5;">
            <?= TrustShellEmployeePortalUI::h((string)$access['reason']) ?>
          </p>
        </div>
      <?php else: ?>
        <!-- Section 1: Active Operational Identity & Access Summary -->
        <div class="panel">
          <h3 style="margin-top: 0;">1. Verified Responder Session</h3>
          <p style="margin: 6px 0 0; font-size: 14px; line-height: 1.5;">
            Signed in as <strong><?= TrustShellEmployeePortalUI::h((string)$access['responder_role']) ?></strong>
            on <strong><?= TrustShellEmployeePortalUI::h((string)$access['credential_type']) ?></strong> badge
            <strong><?= TrustShellEmployeePortalUI::h((string)$access['badge_number']) ?></strong>
            (Department: <strong><?= TrustShellEmployeePortalUI::h((string)$access['department_code']) ?></strong>,
            Unit: <strong><?= TrustShellEmployeePortalUI::h((string)$access['unit_assignment']) ?></strong>).
            Security Level: <strong>Level <?= (int)$access['security_level'] ?></strong>.
            Sign-In Method: <strong><?= TrustShellEmployeePortalUI::h((string)$access['signin_label']) ?></strong>.
          </p>
        </div>

        <!-- Section 2: Dispatch & Operational Feeds Filtered by Security Level & Sign-In Strength -->
        <div class="panel">
          <h3 style="margin-top: 0;">2. Dispatch &amp; Operational Instructions</h3>
          <div class="hint">
            Items shown depend on your assigned security level and how you signed in.
          </div>

          <?php foreach ($dispatchFeed as $entry): ?>
            <?php
              $minLvl = (int)($entry['min_level'] ?? 1);
              $minAss = (int)($entry['min_assurance'] ?? 1);
              $permitted = TrustShellEmployeePortalUI::canAccessModule($access, $minLvl, $minAss);
            ?>
            <div class="card">
              <?php if ($permitted): ?>
                <strong><?= TrustShellEmployeePortalUI::h((string)($entry['title'] ?? 'Directive')) ?></strong>
                <div class="hint">
                  Requires Security Level <?= $minLvl ?> and Sign-In Assurance Tier <?= $minAss ?>+
                </div>
                <p style="margin: 8px 0 0; font-size: 14px; line-height: 1.45;">
                  <?= TrustShellEmployeePortalUI::h((string)($entry['detail'] ?? '')) ?>
                </p>
              <?php else: ?>
                <span class="restricted-text">Restricted Directive (<?= TrustShellEmployeePortalUI::h((string)($entry['id'] ?? 'LOCKED')) ?>)</span>
                <p style="margin: 6px 0 0; font-size: 13px; line-height: 1.45;">
                  Requires Security Level <?= $minLvl ?> and Sign-In Assurance Tier <?= $minAss ?>+.
                  Your current session is Security Level <?= (int)$access['security_level'] ?>
                  via <?= TrustShellEmployeePortalUI::h((string)$access['signin_label']) ?>.
                </p>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </div>

        <!-- Section 3: Elevated Modules (Tactical & Command) -->
        <div class="panel">
          <h3 style="margin-top: 0;">3. Elevated Security Modules</h3>
          <div class="card">
            <strong>Tactical &amp; Incident Channel (Security Level 2+, Tap or Biometric Sign-In)</strong>
            <p style="margin: 6px 0 0; font-size: 13px;">
              <?= $canViewTacticalFeed
                  ? 'Unlocked: Tactical routing and active unit channel controls are available for your session.'
                  : 'Restricted: Requires Security Level 2 or higher and an RFID/CAC tap or biometric sign-in.' ?>
            </p>
          </div>
          <div class="card">
            <strong>Command / Restricted Directives (Security Level 3, Tap + Biometric Sign-In)</strong>
            <p style="margin: 6px 0 0; font-size: 13px;">
              <?= $canViewCommandFeed
                  ? 'Unlocked: Command-level directives and restricted unit coordination are available for your session.'
                  : 'Restricted: Requires Security Level 3 and an RFID/CAC NFC tap paired with biometric verification.' ?>
            </p>
          </div>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <!-- Trust-Shell Footer Landmark -->
  <footer class="ts-footer" id="trust-shell-footer" data-include-url="<?= TrustShellEmployeePortalUI::h(TrustShellEmployeePortalUI::FOOTER_URL) ?>">
    <span>Trust-Shell Browser — Employee Portal</span>
    <a class="inc-link" href="<?= TrustShellEmployeePortalUI::h(TrustShellEmployeePortalUI::FOOTER_URL) ?>">Footer</a>
  </footer>
</body>
</html>
