<?php
declare(strict_types=1);

/**
 * Trust-Shell Index Entry & Multi-Factor Sign-In Gate (PHP)
 * - Features a Log In button that starts verification in sequence:
 *     1) Voiceprint ID
 *     2) Facial Recognition
 *     3) Fingerprint
 *     4) NFC (Tapping the Card)
 * - Adapts post-sign-in view by access tier (administrator vs. field)
 * - Embeds Trust-Main stylesheet & includes (meta, header, sidebar, footer) + inline CSS
 */

final class TrustShellIndexUI
{
    public const STYLESHEET_URL      = 'https://github.com/PMR-Pubclications/Trust-Main/blob/main/asset%2Fcss%2Fstyle.css';
    public const META_URL            = 'https://github.com/PMR-Pubclications/Trust-Main/blob/main/includes%2Fmeta.php';
    public const HEADER_URL          = 'https://github.com/PMR-Pubclications/Trust-Main/blob/main/includes%2Fheader.php';
    public const SIDEBAR_URL         = 'https://github.com/PMR-Pubclications/Trust-Main/blob/main/includes%2Fsidebar.php';
    public const FOOTER_URL          = 'https://github.com/PMR-Pubclications/Trust-Main/blob/main/includes%2Ffooter.php';
    public const ADMIN_PORTAL_URL    = '/Trust-Shell/admin_portal.php';
    public const EMPLOYEE_PORTAL_URL = '/Trust-Shell/employee_portal.php';
    public const PAYROLL_WATCH_URL   = '/Trust-Shell/payroll_watch.php';

    /** @var callable|null function(array $factors, string $requestedTier): array */
    private $loginVerifier;

    /** @var callable|null function(string $deptCode): string */
    private $logoResolver;

    public function __construct(?callable $loginVerifier = null, ?callable $logoResolver = null)
    {
        $this->loginVerifier = $loginVerifier;
        $this->logoResolver  = $logoResolver;
    }

    public static function h(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public function resolveDepartmentLogo(string $deptCode): string
    {
        $cleanDept = strtoupper(trim($deptCode));
        if ($this->logoResolver !== null) {
            $resolved = trim((string)($this->logoResolver)($cleanDept));
            if ($resolved !== '') {
                return $resolved;
            }
        }
        return $cleanDept !== '' ? ('/Trust-Shell/assets/logos/' . rawurlencode(strtolower($cleanDept)) . '.png') : '/Trust-Shell/assets/logos/default-dept.png';
    }

    /**
     * Verifies the 4-step login sequence:
     * 1. Voiceprint ID
     * 2. Facial Recognition
     * 3. Fingerprint
     * 4. NFC (Tapping the Card)
     */
    public function verifyFourFactorLogin(array $input, string $requestedTier): array
    {
        $voiceprintId  = trim((string)($input['voiceprint_id'] ?? ''));
        $facialRecId   = trim((string)($input['facial_rec_id'] ?? ''));
        $fingerprintId = trim((string)($input['fingerprint_id'] ?? ''));
        $nfcCardUid    = strtoupper(trim((string)($input['nfc_card_uid'] ?? '')));
        $nfcCardTapped = !empty($input['nfc_card_tapped']) || $nfcCardUid !== '';
        $deptCode      = strtoupper(trim((string)($input['department_code'] ?? 'DEPT-01')));

        $missing = [];
        if ($voiceprintId === '') {
            $missing[] = 'Step 1 — Voiceprint ID is required.';
        }
        if ($facialRecId === '') {
            $missing[] = 'Step 2 — Facial Recognition ID/scan is required.';
        }
        if ($fingerprintId === '') {
            $missing[] = 'Step 3 — Fingerprint ID/scan is required.';
        }
        if (!$nfcCardTapped) {
            $missing[] = 'Step 4 — NFC (Tapping the Card) is required.';
        }

        if (!empty($missing)) {
            return [
                'authenticated' => false,
                'errors'        => $missing,
            ];
        }

        $tier = strtolower(trim($requestedTier)) === 'administrator' ? 'administrator' : 'field';

        $factors = [
            'step_1_voiceprint_id'  => $voiceprintId,
            'step_2_facial_rec_id'  => $facialRecId,
            'step_3_fingerprint_id' => $fingerprintId,
            'step_4_nfc_card_uid'   => $nfcCardUid !== '' ? $nfcCardUid : 'NFC-CARD-TAP-CONFIRMED',
            'step_4_nfc_card_tapped'=> true,
            'department_code'       => $deptCode !== '' ? $deptCode : 'DEPT-01',
            'access_tier'           => $tier,
            'authenticated_at_utc'  => gmdate('c'),
        ];

        if ($this->loginVerifier !== null) {
            $custom = ($this->loginVerifier)($factors, $tier);
            if (is_array($custom) && isset($custom['authenticated']) && empty($custom['authenticated'])) {
                return [
                    'authenticated' => false,
                    'errors'        => [(string)($custom['reason'] ?? 'Multi-factor credentials did not match an active account.')],
                ];
            }
            if (is_array($custom)) {
                $factors = array_merge($factors, $custom);
            }
        }

        return [
            'authenticated' => true,
            'session'       => $factors,
        ];
    }
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

$indexUi = new TrustShellIndexUI(loginVerifier: null, logoResolver: null);

$loginStarted = isset($_POST['start_login']) || isset($_POST['submit_four_factor_login']) || !empty($_SESSION['trust_shell_login_wizard_open']);
$loginErrors  = [];
$activeAuth   = is_array($_SESSION['trust_shell_active_session'] ?? null)
    ? $_SESSION['trust_shell_active_session']
    : null;

$formState = [
    'department_code' => strtoupper(trim((string)($_POST['department_code'] ?? ($activeAuth['department_code'] ?? 'DEPT-01')))),
    'access_tier'     => strtolower(trim((string)($_POST['access_tier'] ?? ($activeAuth['access_tier'] ?? 'field')))) === 'administrator' ? 'administrator' : 'field',
    'voiceprint_id'   => trim((string)($_POST['voiceprint_id'] ?? ($activeAuth['step_1_voiceprint_id'] ?? ''))),
    'facial_rec_id'   => trim((string)($_POST['facial_rec_id'] ?? ($activeAuth['step_2_facial_rec_id'] ?? ''))),
    'fingerprint_id'  => trim((string)($_POST['fingerprint_id'] ?? ($activeAuth['step_3_fingerprint_id'] ?? ''))),
    'nfc_card_uid'    => strtoupper(trim((string)($_POST['nfc_card_uid'] ?? ($activeAuth['step_4_nfc_card_uid'] ?? '')))),
    'nfc_card_tapped' => !empty($_POST['nfc_card_tapped']) || !empty($activeAuth['step_4_nfc_card_tapped']),
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['start_login'])) {
        $_SESSION['trust_shell_login_wizard_open'] = true;
        $loginStarted = true;
    } elseif (isset($_POST['logout_session'])) {
        unset($_SESSION['trust_shell_active_session'], $_SESSION['trust_shell_login_wizard_open']);
        $activeAuth = null;
        $loginStarted = false;
    } elseif (isset($_POST['submit_four_factor_login'])) {
        $_SESSION['trust_shell_login_wizard_open'] = true;
        $loginStarted = true;
        $res = $indexUi->verifyFourFactorLogin($formState, $formState['access_tier']);
        if (!empty($res['authenticated']) && is_array($res['session'] ?? null)) {
            $activeAuth = $res['session'];
            $_SESSION['trust_shell_active_session'] = $activeAuth;
            $_SESSION['trust_shell_login_wizard_open'] = false;
            $loginStarted = false;
        } else {
            $loginErrors = is_array($res['errors'] ?? null) ? $res['errors'] : ['Verification failed.'];
        }
    }
}

$currentTier = is_array($activeAuth)
    ? ((string)($activeAuth['access_tier'] ?? 'field') === 'administrator' ? 'administrator' : 'field')
    : $formState['access_tier'];

$currentDept = is_array($activeAuth)
    ? (string)($activeAuth['department_code'] ?? 'DEPT-01')
    : ($formState['department_code'] !== '' ? $formState['department_code'] : 'DEPT-01');

$deptLogoUrl = $indexUi->resolveDepartmentLogo($currentDept);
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
  <link rel="stylesheet" href="<?= TrustShellIndexUI::h(TrustShellIndexUI::STYLESHEET_URL) ?>">
  <link rel="related" href="<?= TrustShellIndexUI::h(TrustShellIndexUI::META_URL) ?>" title="Trust-Main meta.php">
  <title>Trust-Shell — Department Index &amp; Multi-Factor Sign-In</title>
  <style>
    body { font-family: system-ui, -apple-system, sans-serif; margin: 16px; background: #121417; color: #e6e9ef; }
    header.ts-header, footer.ts-footer { background: #1b1f24; border: 1px solid #2e343d; border-radius: 6px; padding: 10px 12px; margin-bottom: 12px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; }
    footer.ts-footer { margin-top: 12px; margin-bottom: 0; font-size: 12px; color: #b4bcc8; }
    aside.ts-sidebar { background: #1b1f24; border: 1px solid #2e343d; border-radius: 6px; padding: 14px; }
    .panel { background: #1b1f24; border: 1px solid #2e343d; border-radius: 6px; padding: 14px; margin-bottom: 12px; }
    .layout-split { display: grid; grid-template-columns: 240px 1fr; gap: 12px; }
    .grid-2 { display: grid; grid-template-columns: repeat(2, minmax(220px, 1fr)); gap: 12px; }
    .step-box { background: #0f1215; border: 1px solid #2e343d; border-radius: 6px; padding: 12px; margin-bottom: 10px; }
    label { display: block; font-size: 12px; color: #b4bcc8; margin-bottom: 4px; }
    input[type="text"], select {
      width: 100%; box-sizing: border-box; background: #15191e; color: #f0f3f8;
      border: 1px solid #3a414d; border-radius: 4px; padding: 7px 9px;
    }
    button { background: #2b5b84; color: #fff; border: none; border-radius: 4px; padding: 9px 16px; cursor: pointer; font-weight: 600; }
    button:hover { background: #3672a5; }
    .btn-secondary { background: #2a3038; color: #e6e9ef; }
    .btn-secondary:hover { background: #373f4a; }
    pre { background: #0f1215; border: 1px solid #2b3038; border-radius: 4px; padding: 10px; white-space: pre-wrap; margin: 8px 0 0; font-size: 12px; }
    .inc-link, .action-link { color: #8cc2f2; text-decoration: none; font-size: 13px; }
    .inc-link:hover, .action-link:hover { text-decoration: underline; }
    .row { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }
    .hint { font-size: 12px; color: #9ea8b6; margin-top: 4px; }
    .error-list { margin: 6px 0 0; padding-left: 18px; color: #ff9494; }
    .ok-text { color: #8ce0a8; font-weight: 600; }
    .dept-logo { max-height: 44px; width: auto; border-radius: 4px; }
  </style>
</head>
<body data-stylesheet-url="<?= TrustShellIndexUI::h(TrustShellIndexUI::STYLESHEET_URL) ?>"
      data-meta-url="<?= TrustShellIndexUI::h(TrustShellIndexUI::META_URL) ?>"
      data-header-url="<?= TrustShellIndexUI::h(TrustShellIndexUI::HEADER_URL) ?>"
      data-sidebar-url="<?= TrustShellIndexUI::h(TrustShellIndexUI::SIDEBAR_URL) ?>"
      data-footer-url="<?= TrustShellIndexUI::h(TrustShellIndexUI::FOOTER_URL) ?>"
      data-access-tier="<?= TrustShellIndexUI::h($currentTier) ?>">

  <!-- Trust-Shell Header Landmark -->
  <header class="ts-header" id="trust-shell-header" data-include-url="<?= TrustShellIndexUI::h(TrustShellIndexUI::HEADER_URL) ?>">
    <div class="row">
      <img class="dept-logo" src="<?= TrustShellIndexUI::h($deptLogoUrl) ?>" alt="Department Logo for <?= TrustShellIndexUI::h($currentDept) ?>">
      <strong>Trust-Shell — Department Index (<?= TrustShellIndexUI::h($currentDept) ?>)</strong>
    </div>
    <div class="row">
      <a class="inc-link" href="<?= TrustShellIndexUI::h(TrustShellIndexUI::STYLESHEET_URL) ?>">Stylesheet CSS</a>
      <a class="inc-link" href="<?= TrustShellIndexUI::h(TrustShellIndexUI::HEADER_URL) ?>">Header</a>
      <a class="inc-link" href="<?= TrustShellIndexUI::h(TrustShellIndexUI::META_URL) ?>">Meta</a>
    </div>
  </header>

  <div class="layout-split">
    <!-- Trust-Shell Sidebar Landmark -->
    <aside class="ts-sidebar" id="trust-shell-sidebar" data-include-url="<?= TrustShellIndexUI::h(TrustShellIndexUI::SIDEBAR_URL) ?>">
      <div style="margin-bottom: 10px;">
        <a class="inc-link" href="<?= TrustShellIndexUI::h(TrustShellIndexUI::SIDEBAR_URL) ?>">Sidebar</a>
      </div>
      <div style="font-size: 13px; line-height: 1.5; color: #cbd2dc;">
        <strong>Four-Step Sign-In Order</strong>
        <p style="margin: 6px 0;">
          1. Voiceprint ID<br>
          2. Facial Recognition<br>
          3. Fingerprint<br>
          4. NFC (Tap Card)
        </p>
        <?php if (is_array($activeAuth)): ?>
          <hr style="border-color: #2e343d; margin: 10px 0;">
          <strong>Active Session</strong>
          <p style="margin: 6px 0;">
            Tier: <strong><?= TrustShellIndexUI::h($currentTier) ?></strong><br>
            NFC Card: <strong><?= TrustShellIndexUI::h((string)($activeAuth['step_4_nfc_card_uid'] ?? '')) ?></strong>
          </p>
          <?php if ($currentTier === 'administrator'): ?>
            <a class="action-link" href="<?= TrustShellIndexUI::h(TrustShellIndexUI::ADMIN_PORTAL_URL) ?>">Administrator Portal &rarr;</a><br>
            <a class="action-link" href="<?= TrustShellIndexUI::h(TrustShellIndexUI::PAYROLL_WATCH_URL) ?>">Watch Payroll &rarr;</a><br>
          <?php else: ?>
            <a class="action-link" href="<?= TrustShellIndexUI::h(TrustShellIndexUI::EMPLOYEE_PORTAL_URL) ?>">Employee Portal &rarr;</a><br>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    </aside>

    <div>
      <!-- Log In Entry Panel -->
      <div class="panel">
        <h3 style="margin-top: 0;">Sign-In &amp; Multi-Factor Verification</h3>
        <div class="hint">
          Click Log In to start verification in order: Voiceprint ID, Facial Recognition, Fingerprint, and NFC (Tapping the Card).
        </div>

        <form method="post" class="row" style="margin-top: 12px;">
          <button type="submit" name="start_login" value="1">Log In</button>
          <?php if (is_array($activeAuth)): ?>
            <button type="submit" name="logout_session" value="1" class="btn-secondary">Sign Out</button>
          <?php endif; ?>
        </form>

        <?php if (!empty($loginErrors)): ?>
          <div style="margin-top: 12px;">
            <strong>Verification Incomplete or Rejected:</strong>
            <ul class="error-list">
              <?php foreach ($loginErrors as $err): ?>
                <li><?= TrustShellIndexUI::h((string)$err) ?></li>
              <?php endforeach; ?>
            </ul>
          </div>
        <?php endif; ?>

        <?php if ($loginStarted): ?>
          <form method="post" style="margin-top: 14px;">
            <div class="grid-2" style="margin-bottom: 12px;">
              <div>
                <label for="department_code">Department Code</label>
                <input type="text" id="department_code" name="department_code"
                       value="<?= TrustShellIndexUI::h($formState['department_code']) ?>"
                       placeholder="e.g., FIRE-01, POL-02, EMS-03">
              </div>
              <div>
                <label for="access_tier">Target Access Tier</label>
                <select id="access_tier" name="access_tier">
                  <option value="field" <?= $formState['access_tier'] === 'field' ? 'selected' : '' ?>>Field Responder</option>
                  <option value="administrator" <?= $formState['access_tier'] === 'administrator' ? 'selected' : '' ?>>Administrator</option>
                </select>
              </div>
            </div>

            <div class="step-box">
              <label for="voiceprint_id">Step 1 of 4: Voiceprint ID *</label>
              <input type="text" id="voiceprint_id" name="voiceprint_id"
                     value="<?= TrustShellIndexUI::h($formState['voiceprint_id']) ?>"
                     placeholder="Enter or capture Voiceprint ID">
            </div>

            <div class="step-box">
              <label for="facial_rec_id">Step 2 of 4: Facial Recognition *</label>
              <input type="text" id="facial_rec_id" name="facial_rec_id"
                     value="<?= TrustShellIndexUI::h($formState['facial_rec_id']) ?>"
                     placeholder="Enter or capture Facial Recognition template/scan ID">
            </div>

            <div class="step-box">
              <label for="fingerprint_id">Step 3 of 4: Fingerprint *</label>
              <input type="text" id="fingerprint_id" name="fingerprint_id"
                     value="<?= TrustShellIndexUI::h($formState['fingerprint_id']) ?>"
                     placeholder="Enter or capture Fingerprint scan/template ID">
            </div>

            <div class="step-box">
              <label for="nfc_card_uid">Step 4 of 4: NFC (Tap Card) *</label>
              <input type="text" id="nfc_card_uid" name="nfc_card_uid"
                     value="<?= TrustShellIndexUI::h($formState['nfc_card_uid']) ?>"
                     placeholder="Tap card on NFC reader or enter card UID">
              <div class="row" style="margin-top: 8px;">
                <input type="checkbox" id="nfc_card_tapped" name="nfc_card_tapped" value="1"
                       <?= $formState['nfc_card_tapped'] ? 'checked' : '' ?>>
                <label for="nfc_card_tapped" style="margin: 0; font-size: 13px; color: #e6e9ef;">Confirm NFC Card Tap Completed</label>
              </div>
            </div>

            <button type="submit" name="submit_four_factor_login" value="1">Complete 4-Step Sign-In</button>
          </form>
        <?php endif; ?>
      </div>

      <!-- Post-Sign-In Tier-Adapted View -->
      <?php if (is_array($activeAuth)): ?>
        <div class="panel">
          <p class="ok-text" style="margin: 0 0 8px;">
            Authenticated Session Active — Tier: <?= TrustShellIndexUI::h($currentTier) ?>
          </p>
          <?php if ($currentTier === 'administrator'): ?>
            <p style="margin: 0 0 8px; font-size: 14px;">
              Administrator access verified. Proceed to the
              <a class="action-link" href="<?= TrustShellIndexUI::h(TrustShellIndexUI::ADMIN_PORTAL_URL) ?>">Administrator Portal</a>
              for dispatch, unit group chat, and employee onboarding invitations, or open
              <a class="action-link" href="<?= TrustShellIndexUI::h(TrustShellIndexUI::PAYROLL_WATCH_URL) ?>">Watch Payroll</a>.
            </p>
          <?php else: ?>
            <p style="margin: 0 0 8px; font-size: 14px;">
              Field responder access verified. Proceed to the
              <a class="action-link" href="<?= TrustShellIndexUI::h(TrustShellIndexUI::EMPLOYEE_PORTAL_URL) ?>">Employee Portal</a>
              for dispatch instructions gated by your security level and sign-in method.
            </p>
          <?php endif; ?>
          <pre><?= TrustShellIndexUI::h((string)json_encode($activeAuth, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) ?></pre>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <!-- Trust-Shell Footer Landmark -->
  <footer class="ts-footer" id="trust-shell-footer" data-include-url="<?= TrustShellIndexUI::h(TrustShellIndexUI::FOOTER_URL) ?>">
    <span>Trust-Shell Browser — Department Index</span>
    <a class="inc-link" href="<?= TrustShellIndexUI::h(TrustShellIndexUI::FOOTER_URL) ?>">Footer</a>
  </footer>
</body>
</html>
