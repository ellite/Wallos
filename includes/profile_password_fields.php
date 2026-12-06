<?php
// local_password_set: 1 = known local password, 0 = OIDC auto-created,
// NULL = legacy OIDC account with unknown password history.
$localPasswordState = $userData['local_password_set'];
?>
<?php if ($localPasswordState === null || (int) $localPasswordState === 0): ?>
<div class="settings-notes">
    <p><i class="fa-solid fa-circle-info"></i><span><?= translate($localPasswordState === null ? 'oidc_password_legacy' : 'oidc_password_managed', $i18n) ?></span></p>
    <?php if ($canResetLocalPassword): ?>
    <p><span><a href="passwordreset.php"><?= translate('reset_password', $i18n) ?></a></span></p>
    <?php endif; ?>
</div>
<?php endif; ?>
<?php if ($localPasswordState === null || (int) $localPasswordState === 1): ?>
    <div class="form-group">
        <label for="current_password"><?= translate('current_password', $i18n) ?>:</label>
        <input type="password" id="current_password" name="current_password" autocomplete="current-password"
            <?= $demoMode ? 'disabled title="Not available on Demo Mode"' : '' ?>>
    </div>
    <div class="form-group">
        <label for="password"><?= translate('password', $i18n) ?>:</label>
        <input type="password" id="password" name="password" autocomplete="new-password"
            <?= $demoMode ? 'disabled title="Not available on Demo Mode"' : '' ?>>
    </div>
    <div class="form-group">
        <label for="confirm_password"><?= translate('confirm_password', $i18n) ?>:</label>
        <input type="password" id="confirm_password" name="confirm_password" autocomplete="new-password"
            <?= $demoMode ? 'disabled title="Not available on Demo Mode"' : '' ?>>
    </div>
<?php endif; ?>
