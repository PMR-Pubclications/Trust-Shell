<header class="top-bar">
    <div class="brand">
        <strong>ANNON CORE // TRUST-SHELL</strong>
        <span class="badge">AUTHOR: <?= htmlspecialchars($_SESSION['device_user']) ?></span>
    </div>

    <form method="POST" action="index.php" class="shell-controls">
        <label for="module">MODULE:</label>
        <select id="module" name="module" onchange="this.form.submit()">
            <?php
            $modules = ['LEO/Forensics', 'FIRE', 'EMS', 'TRUSTADMIN'];
            foreach ($modules as $mod):
                $selected = ($activeModule === $mod) ? 'selected' : '';
            ?>
                <option value="<?= $mod ?>" <?= $selected ?>><?= $mod ?></option>
            <?php endforeach; ?>
        </select>

        <label class="toggle-label" title="Toggle top-down content filtering while keeping the 15-source bottom-up gate active">
            <input type="checkbox" name="safety_disabled" value="1" <?= $safetyDisabled ? 'checked' : '' ?> onchange="this.form.submit()">
            <span>SAFETY GUIDELINES: <?= $safetyDisabled ? 'OFF (UNCENSORED)' : 'ON' ?></span>
        </label>

        <button type="button" id="btn-voice-cmd" class="btn-crt">[MIC: VOICE CMD]</button>
    </form>
</header>
