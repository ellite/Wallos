<?php
error_reporting(E_ERROR | E_PARSE);
require_once '../../includes/connect_endpoint.php';
require_once '../../includes/validate_endpoint.php';
require_once '../../includes/inputvalidation.php';
require_once '../../includes/getsettings.php';
require_once '../../includes/ssrf_helper.php';
require_once '../../includes/http_client.php';
require_once '../../includes/logo_fetch.php';
require_once '../../includes/logo_theme_variant.php';
require_once '../../includes/logo_cleanup.php';
require_once '../../includes/variable_pricing.php';
require_once '../../includes/subscription_payers.php';
require_once '../../includes/payment_schedule.php';
require_once '../../includes/subscription_categories.php';

if (!file_exists('../../images/uploads/logos')) {
    mkdir('../../images/uploads/logos', 0777, true);
    mkdir('../../images/uploads/logos/avatars', 0777, true);
}

require_once __DIR__ . '/../../includes/upload_filename.php';

function sanitizeFilename($filename)
{
    $filename = preg_replace("/[^a-zA-Z0-9\s]/", "", $filename);
    $filename = str_replace(" ", "-", $filename);
    $filename = str_replace(".", "", $filename);
    return $filename;
}

function validateFileExtension($fileExtension)
{
    $allowedExtensions = ['png', 'jpg', 'jpeg', 'gif', 'webp'];
    return in_array($fileExtension, $allowedExtensions);
}

function getLogoFromUrl($url, $uploadDir, $name, $settings, $i18n)
{
    $fetch = wallos_fetch_logo_url($url);
    if (!$fetch['success']) {
        if ($fetch['error'] === 'invalid_url') {
            return ['success' => false, 'message' => 'Invalid URL format.'];
        }
        if ($fetch['error'] === 'invalid_ip') {
            return ['success' => false, 'message' => 'Invalid IP Address.'];
        }
        $message = translate('error_fetching_image', $i18n);
        if ($fetch['curl_error'] !== '') {
            $message .= ': ' . $fetch['curl_error'];
        }
        return ['success' => false, 'message' => $message];
    }

    $fileName = wallos_upload_filename(sanitizeFilename($name), 'png');
    $uploadFile = $uploadDir . $fileName;

    if (saveLogo($fetch['data'], $uploadFile, $name, $settings)) {
        return ['success' => true, 'filename' => $fileName];
    }

    return ['success' => false, 'message' => translate('error_saving_logo', $i18n)];
}

function saveLogo($imageData, $uploadFile, $name, $settings)
{
    $image = imagecreatefromstring($imageData);
    $removeBackground = isset($settings['removeBackground']) && $settings['removeBackground'] === 'true';

    if ($image !== false) {
        $tempFile = tempnam(sys_get_temp_dir(), 'logo');

        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagepng($image, $tempFile);
        imagedestroy($image);

        $newImage = imagecreatefrompng($tempFile);
        if ($newImage !== false) {
            imagealphablending($newImage, false);
            imagesavealpha($newImage, true);

            if ($removeBackground) {
                require_once __DIR__ . '/../../includes/gd_background_removal.php';
                // On palette images imagecolorat() returns palette indexes, not RGB values
                if (!imageistruecolor($newImage)) {
                    imagepalettetotruecolor($newImage);
                    imagealphablending($newImage, false);
                    imagesavealpha($newImage, true);
                }
                // Paint out the corner color with ~10% fuzz
                $corner = imagecolorat($newImage, 0, 0);
                if ((($corner >> 24) & 0x7F) !== 127) {
                    gdRemoveBackgroundColor($newImage, ($corner >> 16) & 0xFF, ($corner >> 8) & 0xFF, $corner & 0xFF);
                }
            }

            // Crop/trim transparent margins
            require_once __DIR__ . '/../../includes/gd_background_removal.php';
            $newImage = gdCropTransparent($newImage, 2);

            $saved = imagepng($newImage, $uploadFile);
            imagedestroy($newImage);
        } else {
            unlink($tempFile);
            return false;
        }

        unlink($tempFile);
        return $saved;
    }

    return false;
}

function resizeAndUploadLogo($uploadedFile, $uploadDir, $name, $settings)
{
    $targetWidth = 135;
    $targetHeight = 42;

    $originalFileName = $uploadedFile['name'];
    $fileExtension = pathinfo($originalFileName, PATHINFO_EXTENSION);
    $fileExtension = validateFileExtension($fileExtension) ? $fileExtension : 'png';
    $fileName = wallos_upload_filename(sanitizeFilename($name), $fileExtension);
    $uploadFile = $uploadDir . $fileName;

    if (move_uploaded_file($uploadedFile['tmp_name'], $uploadFile)) {
        $fileInfo = getimagesize($uploadFile);

        if ($fileInfo !== false) {
            $width = $fileInfo[0];
            $height = $fileInfo[1];

            if ($fileExtension === 'png') {
                $image = imagecreatefrompng($uploadFile);
            } elseif ($fileExtension === 'jpg' || $fileExtension === 'jpeg') {
                $image = imagecreatefromjpeg($uploadFile);
            } elseif ($fileExtension === 'gif') {
                $image = imagecreatefromgif($uploadFile);
            } elseif ($fileExtension === 'webp') {
                $image = imagecreatefromwebp($uploadFile);
            } else {
                return "";
            }

            if ($fileExtension === 'png') {
                imagesavealpha($image, true);
            }

            // Crop/trim transparent margins (ensure we update dimensions after cropping)
            require_once __DIR__ . '/../../includes/gd_background_removal.php';
            $image = gdCropTransparent($image, 2);
            $width = imagesx($image);
            $height = imagesy($image);

            $newWidth = $width;
            $newHeight = $height;

            if ($width > $targetWidth) {
                $newWidth = (int) $targetWidth;
                $newHeight = (int) (($targetWidth / $width) * $height);
            }

            if ($newHeight > $targetHeight) {
                $newWidth = (int) (($targetHeight / $newHeight) * $newWidth);
                $newHeight = (int) $targetHeight;
            }

            $resizedImage = imagecreatetruecolor($newWidth, $newHeight);
            imagesavealpha($resizedImage, true);
            $transparency = imagecolorallocatealpha($resizedImage, 0, 0, 0, 127);
            imagefill($resizedImage, 0, 0, $transparency);
            imagecopyresampled($resizedImage, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

            if ($fileExtension === 'png') {
                $saved = imagepng($resizedImage, $uploadFile);
            } elseif ($fileExtension === 'jpg' || $fileExtension === 'jpeg') {
                $saved = imagejpeg($resizedImage, $uploadFile);
            } elseif ($fileExtension === 'gif') {
                $saved = imagegif($resizedImage, $uploadFile);
            } elseif ($fileExtension === 'webp') {
                $saved = imagewebp($resizedImage, $uploadFile);
            } else {
                return "";
            }

            imagedestroy($image);
            imagedestroy($resizedImage);

            if (!$saved) {
                if (file_exists($uploadFile)) {
                    unlink($uploadFile);
                }
                return "";
            }

            return $fileName;
        }
    }

    return "";
}

$isEdit = isset($_POST['id']) && $_POST['id'] != "";
$name = validate($_POST["name"]);
$price = $_POST['price'];
$hasVariablePrice = isset($_POST['has_variable_price']) ? 1 : 0;
try {
    $priceHistoryFallback = validate_price_history_fallback($_POST['price_history_fallback'] ?? 'previous');
} catch (InvalidArgumentException $error) {
    die(json_encode(['status' => 'Error', 'message' => translate($error->getMessage(), $i18n)]));
}
$priceHistoryJson = $_POST['price_history'] ?? '';
$currencyId = $_POST["currency_id"];
$frequency = $_POST["frequency"];
$cycle = $_POST["cycle"];
$nextPayment = $_POST["next_payment"];
$autoRenew = isset($_POST['auto_renew']) ? true : false;
if (!validate_frequency($cycle, 1, 5)) {
    die(json_encode(['status' => 'Error', 'message' => 'Invalid cycle.']));
}
$cycle = (int)$cycle;
if ($cycle === 5) {
    $frequency = 1;
    $autoRenew = false;
} elseif (!validate_frequency($frequency)) {
    die(json_encode(['status' => 'Error', 'message' => 'Frequency must be an integer between 1 and 366.']));
}
$frequency = (int)$frequency;
if (!wallos_valid_payment_date($nextPayment)) {
    die(json_encode(['status' => 'Error', 'message' => 'Invalid next_payment date.']));
}

$startDate = $_POST["start_date"];
$paymentMethodId = $_POST["payment_method_id"];
$payerIds = parsePayerIds($_POST["payer_user_id"] ?? "");
$payerUserId = $payerIds[0] ?? null;
$categoryIds = withoutNoCategory($db, $userId, parsePayerIds($_POST['category_id'] ?? ""));
$categoryId = $categoryIds[0] ?? null;
$folderId = isset($_POST['folder_id']) && $_POST['folder_id'] != "" ? intval($_POST['folder_id']) : null;
if ($folderId === 0) {
    $folderId = null;
}
if ($folderId !== null) {
    $folderCheck = $db->prepare("SELECT id FROM folders WHERE id = :id AND user_id = :userId");
    $folderCheck->bindParam(':id', $folderId, SQLITE3_INTEGER);
    $folderCheck->bindParam(':userId', $userId, SQLITE3_INTEGER);
    $folderResult = $folderCheck->execute();
    if (!$folderResult || !$folderResult->fetchArray()) {
        $folderId = null;
    }
}
$notes = validate_markdown($_POST["notes"]);
$url = validate($_POST['url']);
$logoUrl = validate($_POST['logo-url']);
$logo = "";
$logoError = "";
$notify = isset($_POST['notifications']) ? true : false;
$notifyDaysBefore = $_POST['notify_days_before'];
$inactive = isset($_POST['inactive']) ? true : false;
$cancellationDate = $_POST['cancellation_date'] ?? null;
$replacementSubscriptionId = $_POST['replacement_subscription_id'];

$historyEntries = null;
try {
    if ($hasVariablePrice === 1) {
        if (!variable_pricing_supports_cycle($cycle, $frequency)) {
            throw new InvalidArgumentException('variable_price_monthly_only');
        }
        $historyEntries = parse_price_history_json($priceHistoryJson);
    }
} catch (InvalidArgumentException $error) {
    rejectSubscriptionInput(translate($error->getMessage(), $i18n));
}

if ($replacementSubscriptionId == 0 || $inactive == 0) {
    $replacementSubscriptionId = null;
}

// Nothing replaces itself.
if ($isEdit && (int) $replacementSubscriptionId === (int) $_POST['id']) {
    $replacementSubscriptionId = null;
}

if ($replacementSubscriptionId !== null) {
    $ownerCheck = $db->prepare("SELECT id FROM subscriptions WHERE id = :id AND user_id = :userId");
    $ownerCheck->bindParam(':id', $replacementSubscriptionId, SQLITE3_INTEGER);
    $ownerCheck->bindParam(':userId', $userId, SQLITE3_INTEGER);
    $ownerResult = $ownerCheck->execute();
    if (!$ownerResult || !$ownerResult->fetchArray()) {
        $replacementSubscriptionId = null;
    }
}

// Reject any foreign key that doesn't belong to the authenticated user, so a
// subscription can't be attached to another tenant's currency/category/
// household member/payment method (IDs are global auto-increment integers
// and easily enumerable).
function rejectSubscriptionInput($message)
{
    header('Content-Type: application/json');
    echo json_encode(['status' => 'Error', 'message' => $message]);
    exit();
}

// The edited subscription itself must belong to the user too. The UPDATE is
// scoped by user_id and silently changes nothing for a foreign id, but the
// payer and category links below are rewritten by subscription id alone.
$previousNextPayment = null;
if ($isEdit) {
    $editStmt = $db->prepare("SELECT id FROM subscriptions WHERE id = :id AND user_id = :userId");
    $editStmt->bindValue(':id', (int) $_POST['id'], SQLITE3_INTEGER);
    $editStmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $editResult = $editStmt->execute();
    if (!$editResult || !$editResult->fetchArray()) {
        rejectForeignId('The specified subscription does not exist or does not belong to you.');
    }
    $previousNextPayment = $db->querySingle('SELECT next_payment FROM subscriptions WHERE id = ' . (int) $_POST['id']);
}

$currStmt = $db->prepare("SELECT id FROM currencies WHERE id = :id AND user_id = :userId");
$currStmt->bindParam(':id', $currencyId, SQLITE3_INTEGER);
$currStmt->bindParam(':userId', $userId, SQLITE3_INTEGER);
$currResult = $currStmt->execute();
if (!$currResult || !$currResult->fetchArray()) {
    rejectSubscriptionInput('The specified currency does not exist or does not belong to you.');
}

if (!categoriesBelongToUser($db, $userId, $categoryIds)) {
    rejectSubscriptionInput('The specified category does not exist or does not belong to you.');
}

if (!payersBelongToUser($db, $userId, $payerIds)) {
    rejectSubscriptionInput('The specified household member does not exist or does not belong to you.');
}

if ($paymentMethodId !== null && $paymentMethodId !== '') {
    $pmStmt = $db->prepare("SELECT id FROM payment_methods WHERE id = :id AND (user_id = :userId OR user_id = 0 OR user_id IS NULL)");
    $pmStmt->bindParam(':id', $paymentMethodId, SQLITE3_INTEGER);
    $pmStmt->bindParam(':userId', $userId, SQLITE3_INTEGER);
    $pmResult = $pmStmt->execute();
    if (!$pmResult || !$pmResult->fetchArray()) {
        rejectSubscriptionInput('The specified payment method does not exist or does not belong to you.');
    }
}

if ($logoUrl !== "") {
    $result = getLogoFromUrl($logoUrl, '../../images/uploads/logos/', $name, $settings, $i18n);
    if ($result['success']) {
        $logo = $result['filename'];
    } else {
        $logoError = $result['message'];
    }
} else {
    if (!empty($_FILES['logo']['name'])) {
        $fileType = mime_content_type($_FILES['logo']['tmp_name']);
        if (strpos($fileType, 'image') === false) {
            echo translate("fill_all_fields", $i18n);
            exit();
        }
        $logo = resizeAndUploadLogo($_FILES['logo'], '../../images/uploads/logos/', $name, $settings);
        if ($logo === "") {
            $logoError = translate('error_saving_logo', $i18n);
        }
    }
}

$logoTextColor = null;
$logoVariant = null;
$removeBackgroundEnabled = isset($settings['removeBackground']) && $settings['removeBackground'] === 'true';

// Themed variant generation piggybacks on the same "remove background"
// setting: both only make sense for logos we're already reprocessing, and
// this avoids running pixel classification on every single upload.
if ($logo !== "" && $removeBackgroundEnabled) {
    $logoExtension = strtolower(pathinfo($logo, PATHINFO_EXTENSION));
    $logoPath = '../../images/uploads/logos/' . $logo;

    if ($logoExtension === 'png' || $logoExtension === 'webp') {
        $sourceImage = $logoExtension === 'png' ? imagecreatefrompng($logoPath) : imagecreatefromwebp($logoPath);

        if ($sourceImage !== false) {
            imagealphablending($sourceImage, false);
            imagesavealpha($sourceImage, true);

            $logoTextColor = classifyLogoTextColor($sourceImage);

            if ($logoTextColor !== null) {
                $variantImage = generateThemedLogoVariant($sourceImage);
                $logoVariant = pathinfo($logo, PATHINFO_FILENAME) . '-variant.png';
                imagepng($variantImage, '../../images/uploads/logos/' . $logoVariant);
                imagedestroy($variantImage);
            }

            imagedestroy($sourceImage);
        }
    }
}

if (!$isEdit) {
    $sql = "INSERT INTO subscriptions (
                        name, logo, price, currency_id, next_payment, cycle, frequency, notes,
                        payment_method_id, payer_user_id, category_id, folder_id, notify, inactive, url,
                        notify_days_before, user_id, cancellation_date, replacement_subscription_id,
                        auto_renew, start_date, logo_text_color, logo_variant, has_variable_price, price_history_fallback
                    ) VALUES (
                        :name, :logo, :price, :currencyId, :nextPayment, :cycle, :frequency, :notes,
                        :paymentMethodId, :payerUserId, :categoryId, :folderId, :notify, :inactive, :url,
                        :notifyDaysBefore, :userId, :cancellationDate, :replacement_subscription_id,
                        :autoRenew, :startDate, :logoTextColor, :logoVariant, :hasVariablePrice, :priceHistoryFallback
                    )";
} else {
    $id = $_POST['id'];

    // When the logo is being replaced, remember the old files so they can be
    // removed after the update instead of lingering as orphans.
    $oldLogo = null;
    $oldLogoVariant = null;
    if ($logo != "") {
        $oldLogoStmt = $db->prepare("SELECT logo, logo_variant FROM subscriptions WHERE id = :id AND user_id = :userId");
        $oldLogoStmt->bindParam(':id', $id, SQLITE3_INTEGER);
        $oldLogoStmt->bindParam(':userId', $userId, SQLITE3_INTEGER);
        $oldLogoResult = $oldLogoStmt->execute();
        if ($oldLogoResult && ($oldLogoRow = $oldLogoResult->fetchArray(SQLITE3_ASSOC))) {
            $oldLogo = $oldLogoRow['logo'];
            $oldLogoVariant = $oldLogoRow['logo_variant'];
        }
    }

    $sql = "UPDATE subscriptions SET
                        name = :name,
                        price = :price,
                        currency_id = :currencyId,
                        next_payment = :nextPayment,
                        auto_renew = :autoRenew,
                        start_date = :startDate,
                        cycle = :cycle, 
                        frequency = :frequency, 
                        notes = :notes, 
                        payment_method_id = :paymentMethodId,
                        payer_user_id = :payerUserId, 
                        category_id = :categoryId,
                        folder_id = :folderId,
                        notify = :notify,
                        inactive = :inactive, 
                        url = :url, 
                        notify_days_before = :notifyDaysBefore, 
                        cancellation_date = :cancellationDate, 
                        replacement_subscription_id = :replacement_subscription_id,
                        has_variable_price = :hasVariablePrice, price_history_fallback = :priceHistoryFallback";

    if ($logo != "") {
        $sql .= ", logo = :logo, logo_text_color = :logoTextColor, logo_variant = :logoVariant";
    }

    $sql .= " WHERE id = :id AND user_id = :userId";
}

$stmt = $db->prepare($sql);
$stmt->bindParam(':name', $name, SQLITE3_TEXT);
if ($logo != "") {
    $stmt->bindParam(':logo', $logo, SQLITE3_TEXT);
    $stmt->bindParam(':logoTextColor', $logoTextColor, SQLITE3_TEXT);
    $stmt->bindParam(':logoVariant', $logoVariant, SQLITE3_TEXT);
}
$stmt->bindParam(':price', $price, SQLITE3_FLOAT);
$stmt->bindParam(':currencyId', $currencyId, SQLITE3_INTEGER);
$stmt->bindParam(':nextPayment', $nextPayment, SQLITE3_TEXT);
$stmt->bindParam(':autoRenew', $autoRenew, SQLITE3_INTEGER);
$stmt->bindParam(':startDate', $startDate, SQLITE3_TEXT);
$stmt->bindParam(':cycle', $cycle, SQLITE3_INTEGER);
$stmt->bindParam(':frequency', $frequency, SQLITE3_INTEGER);
$stmt->bindParam(':notes', $notes, SQLITE3_TEXT);
$stmt->bindParam(':paymentMethodId', $paymentMethodId, SQLITE3_INTEGER);
$stmt->bindParam(':payerUserId', $payerUserId, SQLITE3_INTEGER);
$stmt->bindParam(':categoryId', $categoryId, SQLITE3_INTEGER);
$stmt->bindParam(':folderId', $folderId, SQLITE3_INTEGER);
$stmt->bindParam(':notify', $notify, SQLITE3_INTEGER);
$stmt->bindParam(':inactive', $inactive, SQLITE3_INTEGER);
$stmt->bindParam(':url', $url, SQLITE3_TEXT);
$stmt->bindParam(':notifyDaysBefore', $notifyDaysBefore, SQLITE3_INTEGER);
$stmt->bindParam(':cancellationDate', $cancellationDate, SQLITE3_TEXT);
if ($isEdit) {
    $stmt->bindParam(':id', $id, SQLITE3_INTEGER);
}
$stmt->bindParam(':userId', $userId, SQLITE3_INTEGER);
$stmt->bindParam(':replacement_subscription_id', $replacementSubscriptionId, SQLITE3_INTEGER);
$stmt->bindValue(':priceHistoryFallback', $priceHistoryFallback, SQLITE3_TEXT);
$stmt->bindParam(':hasVariablePrice', $hasVariablePrice, SQLITE3_INTEGER);

try {
    $savedId = save_subscription_with_price_history(
        $db, $stmt, (int) $userId, $isEdit ? (int) $id : null, $historyEntries
    );
} catch (InvalidArgumentException $error) {
    rejectSubscriptionInput(translate($error->getMessage(), $i18n));
}

if ($savedId !== null) {
    $success['status'] = "Success";
    $text = $isEdit ? "updated" : "added";
    $success['message'] = translate('subscription_' . $text . '_successfuly', $i18n);
    if ($logoError !== "") {
        $success['logo_warning'] = $logoError;
    }

    $savedSubscriptionId = $savedId;
    saveSubscriptionPayers($db, $savedSubscriptionId, $payerIds);
    saveSubscriptionCategories($db, $savedSubscriptionId, $categoryIds);
    wallos_save_anchor_date($db, $savedSubscriptionId, $previousNextPayment, $startDate);

    // The logo was just replaced: drop the previous files if nothing else uses them.
    if ($isEdit && $logo != "") {
        if ($oldLogo !== null && $oldLogo !== $logo) {
            deleteLogoFileIfUnused($db, $oldLogo, '../../images/uploads/logos/');
        }
        if ($oldLogoVariant !== null && $oldLogoVariant !== $logoVariant) {
            deleteLogoFileIfUnused($db, $oldLogoVariant, '../../images/uploads/logos/');
        }
    }

    header('Content-Type: application/json');
    echo json_encode($success);
    exit();
} else {
    header('Content-Type: application/json');
    echo json_encode(['status' => 'Error', 'message' => translate('error', $i18n)]);
}
$db->close();
?>