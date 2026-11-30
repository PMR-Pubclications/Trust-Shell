<?php
session_start();

// Match document author to the user currently logged into the device
$deviceUser = getenv('USER') ?: getenv('USERNAME') ?: get_current_user() ?: 'Unknown_Device_User';
$_SESSION['device_user'] = $deviceUser;

// Default session controls
$activeModule   = $_POST['module'] ?? ($_SESSION['module'] ?? 'LEO/Forensics');
$safetyDisabled = isset($_POST['safety_disabled']) ? (bool)$_POST['safety_disabled'] : ($_SESSION['safety_disabled'] ?? false);
$citationStyle  = $_POST['citation_style'] ?? ($_SESSION['citation_style'] ?? 'MLA');

$_SESSION['module']          = $activeModule;
$_SESSION['safety_disabled'] = $safetyDisabled;
$_SESSION['citation_style']  = $citationStyle;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ANNON // TRUST-SHELL Command Console</title>
    <link rel="stylesheet" href="assets/terminal.css">
</head>
<body>
    <div class="crt-shell">
        <?php include __DIR__ . '/partials/header_bar.php'; ?>

        <main class="grid-layout">
            <?php include __DIR__ . '/partials/workspace_panel.php'; ?>
            <?php include __DIR__ . '/partials/bib_panel.php'; ?>
        </main>

        <footer class="status-bar">
            <span id="hw-status">[HW-LINK: AudioVideoEngine-CPP READY]</span>
            <span id="sync-status">[DUAL-SAVE: DEVICE + CLOUD ARMED]</span>
            <span id="kbd-hint">[F2: VOICE TOGGLE | CTRL+S: DUAL SAVE | CTRL+B: COMPILE MLA BIB]</span>
        </footer>
    </div>

    <script src="assets/console.js"></script>
</body>
</html>
