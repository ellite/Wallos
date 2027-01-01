<?php
/*
This API Endpoint accepts POST requests only.
It receives the following parameters:
- api_key: the API key of the user (for Wallos authentication).
- action: the action to perform ('add', 'edit', 'delete').
- id / subscription_id: (required for 'edit' and 'delete') the ID of the subscription.

For 'add' and 'edit' actions (all optional for 'edit'):
- name: the name of the subscription.
- price: the price of the subscription (float).
- currency_id: the currency ID of the subscription (integer).
- frequency: the payment frequency (integer).
- cycle: the payment cycle (integer: 1-days, 2-weeks, 3-months, 4-years, 5-one-time).
- next_payment: the next payment date (YYYY-MM-DD).
- start_date: the start date of the subscription (YYYY-MM-DD).
- auto_renew: whether the subscription auto renews (1 or 0, default 1).
- payment_method_id: the payment method ID (integer).
- payer_user_id: the household member payer ID (integer), or several IDs separated by commas (1,2) / as an array
  (payer_user_id[]=1&payer_user_id[]=2) when the subscription is shared. The first one is the primary payer.
- category_id: the category ID (integer), or several IDs separated by commas (1,2) / as an array
  (category_id[]=1&category_id[]=2) when the subscription belongs to more than one. The first one is the primary category.
- folder_id: the folder ID (integer); empty or 0 for none.
- notes: subscription notes (string, Markdown supported).
- url: subscription URL (string).
- logo_url: an image URL to download as the logo (string).
- logo: direct image file upload for the logo.
- remove_logo: for 'edit', 1 to leave the subscription without a logo (ignored when a new one is sent).
- notify / notifications: whether to send payment notifications (1 or 0).
- notify_days_before: how many days before to send notification (integer).
- inactive: whether the subscription is inactive (1 or 0).
- cancellation_date: the cancellation date (YYYY-MM-DD).
- trial_end_date: the day a free trial turns into a paid subscription (YYYY-MM-DD). The subscription costs nothing before it.
  next_payment, the first payment, must not be before it. Empty for no trial.
- replacement_subscription_id: the ID of the replacement subscription (integer).

It returns a JSON object with the following properties:
- success: whether the request was successful (boolean).
- title: the title of the response (string).
- message: detailed information or error message (string).
- subscriptionId: (only for successful 'add' action) the ID of the newly created subscription (integer).
- logo_warning: (optional) present when logo_url/logo was given but saving it failed; the subscription is still saved without changing its logo (string).

Example response:
{
  "success": true,
  "title": "Subscription added",
  "subscriptionId": 55,
  "message": "Subscription added successfully."
}
*/

error_reporting(E_ERROR | E_PARSE);
require_once '../../includes/connect_endpoint.php';
require_once '../../includes/api_helpers.php';
require_once '../../includes/inputvalidation.php';
require_once '../../includes/ssrf_helper.php';
require_once '../../includes/http_client.php';
require_once '../../includes/logo_fetch.php';
require_once '../../includes/logo_theme_variant.php';
require_once '../../includes/subscription_payers.php';
require_once '../../includes/subscription_categories.php';
require_once '../../includes/payment_schedule.php';

header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode([
        'success' => false,
        'title' => 'Invalid request method',
        'message' => 'Only POST requests are allowed.'
    ]);
    exit;
}

$apiKey = wallos_api_key_from_headers() ?? $_POST['api_key'] ?? $_POST['apiKey'] ?? null;

// Authenticate user first
if (!$apiKey) {
    echo json_encode([
        'success' => false,
        'title' => 'Missing API key',
        'message' => 'API key is required.'
    ]);
    exit;
}

$sql = "SELECT * FROM user WHERE api_key = :apiKey";
$stmt = $db->prepare($sql);
$stmt->bindValue(':apiKey', $apiKey, SQLITE3_TEXT);
$result = $stmt->execute();
$user = $result->fetchArray(SQLITE3_ASSOC);

if (!$user) {
    echo json_encode([
        'success' => false,
        'title' => 'Unauthorized',
        'message' => 'Invalid API key.'
    ]);
    exit;
}

$userId = $user['id'];
$action = $_POST['action'] ?? null;

if (!$action || !in_array($action, ['add', 'edit', 'delete'], true)) {
    echo json_encode([
        'success' => false,
        'title' => 'Invalid action',
        'message' => 'Action must be "add", "edit", or "delete".'
    ]);
    exit;
}

// Load user settings now that user is authenticated
require_once '../../includes/getsettings.php';

$removeBackgroundEnabled = isset($settings['removeBackground']) && $settings['removeBackground'] === 'true';

if (!file_exists('../../images/uploads/logos')) {
    mkdir('../../images/uploads/logos', 0777, true);
    mkdir('../../images/uploads/logos/avatars', 0777, true);
}

// Image Helper Functions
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

function getLogoFromUrl($url, $uploadDir, $name, $settings)
{
    $fetch = wallos_fetch_logo_url($url);
    if (!$fetch['success']) {
        $messages = ['invalid_url' => 'Invalid URL format.', 'invalid_ip' => 'Invalid IP Address.'];
        return ['success' => false, 'message' => $messages[$fetch['error']] ?? 'Failed to fetch image.'];
    }

    $fileName = wallos_upload_filename(sanitizeFilename($name), 'png');
    $uploadFile = $uploadDir . $fileName;

    if (saveLogo($fetch['data'], $uploadFile, $name, $settings)) {
        return ['success' => true, 'filename' => $fileName];
    }

    return ['success' => false, 'message' => 'Failed to save logo image.'];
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
                if (!imageistruecolor($newImage)) {
                    imagepalettetotruecolor($newImage);
                    imagealphablending($newImage, false);
                    imagesavealpha($newImage, true);
                }
                $corner = imagecolorat($newImage, 0, 0);
                if ((($corner >> 24) & 0x7F) !== 127) {
                    gdRemoveBackgroundColor($newImage, ($corner >> 16) & 0xFF, ($corner >> 8) & 0xFF, $corner & 0xFF);
                }
            }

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

function validateDate($date, $format = 'Y-m-d') {
    $d = DateTime::createFromFormat($format, $date);
    return $d && $d->format($format) === $date;
}

// Themed variant generation piggybacks on the same "remove background"
// setting: both only make sense for logos we're already reprocessing, and
// this avoids running pixel classification on every single upload.
function generateLogoThemeVariant($logo, $removeBackgroundEnabled)
{
    $logoTextColor = null;
    $logoVariant = null;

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

    return [$logoTextColor, $logoVariant];
}

function requireOwnFolder($db, $userId, $folderId)
{
    if ($folderId === null) {
        return;
    }
    $stmt = $db->prepare("SELECT id FROM folders WHERE id = :id AND user_id = :userId");
    $stmt->bindValue(':id', $folderId, SQLITE3_INTEGER);
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    if (!$stmt->execute()->fetchArray()) {
        echo json_encode([
            'success' => false,
            'title' => 'Invalid folder ID',
            'message' => 'The specified folder does not exist or does not belong to you.'
        ]);
        exit;
    }
}

switch ($action) {
    case 'add':
        $name = $_POST['name'] ?? null;
        $price = $_POST['price'] ?? null;
        $currencyId = $_POST['currency_id'] ?? null;
        $frequency = $_POST['frequency'] ?? null;
        $cycle = $_POST['cycle'] ?? null;
        if (validate_frequency($cycle, 5, 5)) {
            $frequency = 1;
        }
        $nextPayment = $_POST['next_payment'] ?? null;
        $startDate = $_POST['start_date'] ?? date('Y-m-d');
        
        $autoRenew = $_POST['auto_renew'] ?? '1';
        $autoRenew = ($autoRenew === '0' || $autoRenew === 0) ? 0 : 1;

        $paymentMethodId = $_POST['payment_method_id'] ?? null;
        if ($paymentMethodId === '') {
            $paymentMethodId = null;
        }
        $payerIds = parsePayerIds($_POST['payer_user_id'] ?? []);
        $payerUserId = $payerIds[0] ?? null;
        $categoryIds = withoutNoCategory($db, $userId, parsePayerIds($_POST['category_id'] ?? []));
        $categoryId = $categoryIds[0] ?? null;
        
        $folderId = intval($_POST['folder_id'] ?? 0) ?: null;
        $notes = isset($_POST['notes']) ? validate_markdown($_POST['notes']) : '';
        $url = isset($_POST['url']) ? validate($_POST['url']) : '';
        
        $notify = $_POST['notify'] ?? $_POST['notifications'] ?? '0';
        $notify = ($notify === '1' || $notify === 1) ? 1 : 0;
        $notifyDaysBefore = isset($_POST['notify_days_before']) ? ($_POST['notify_days_before'] === '' ? null : intval($_POST['notify_days_before'])) : null;
        
        $inactive = $_POST['inactive'] ?? '0';
        $inactive = ($inactive === '1' || $inactive === 1) ? 1 : 0;
        
        $cancellationDate = $_POST['cancellation_date'] ?? null;
        if ($cancellationDate === '') {
            $cancellationDate = null;
        }
        $trialEndDate = (int) $cycle === 5 ? null : (($_POST['trial_end_date'] ?? '') ?: null);

        $replacementSubscriptionId = $_POST['replacement_subscription_id'] ?? null;
        if ($replacementSubscriptionId === '0' || $replacementSubscriptionId === 0 || $replacementSubscriptionId === '' || $inactive === 0) {
            $replacementSubscriptionId = null;
        }

        if (!validate_frequency($frequency)) {
            echo json_encode(['success' => false, 'title' => 'Invalid parameter',
                'message' => 'Parameter "frequency" must be an integer between 1 and 366.']);
            exit;
        }
        $frequency = (int)$frequency;

        // Validate required fields
        if (!$name || trim($name) === '' || $price === null || !$currencyId || !$frequency || !$cycle || !$nextPayment) {
            echo json_encode([
                'success' => false,
                'title' => 'Missing parameters',
                'message' => 'Parameters "name", "price", "currency_id", "frequency", "cycle", and "next_payment" are required.'
            ]);
            exit;
        }

        $name = validate($name);
        $price = floatval($price);
        $currencyId = intval($currencyId);
        $frequency = intval($frequency);
        $cycle = validate_frequency($cycle, 1, 5) ? (int)$cycle : 0;

        if (!in_array($cycle, [1, 2, 3, 4, 5], true)) {
            echo json_encode([
                'success' => false,
                'title' => 'Invalid parameter',
                'message' => 'Parameter "cycle" must be 1 (Days), 2 (Weeks), 3 (Months), 4 (Years), or 5 (One-time).'
            ]);
            exit;
        }

        if ($cycle === 5) {
            $autoRenew = 0;
        }

        // Validate Dates
        if (!validateDate($nextPayment)) {
            echo json_encode([
                'success' => false,
                'title' => 'Invalid date',
                'message' => 'Parameter "next_payment" must be a valid date in YYYY-MM-DD format.'
            ]);
            exit;
        }
        if ($startDate && !validateDate($startDate)) {
            echo json_encode([
                'success' => false,
                'title' => 'Invalid date',
                'message' => 'Parameter "start_date" must be a valid date in YYYY-MM-DD format.'
            ]);
            exit;
        }
        if ($trialEndDate !== null && !wallos_valid_trial_end($trialEndDate, $nextPayment)) {
            echo json_encode([
                'success' => false,
                'title' => 'Invalid trial end date',
                'message' => 'Parameter "trial_end_date" must be a valid date in YYYY-MM-DD format, not after "next_payment".'
            ]);
            exit;
        }

        if ($cancellationDate && !validateDate($cancellationDate)) {
            echo json_encode([
                'success' => false,
                'title' => 'Invalid date',
                'message' => 'Parameter "cancellation_date" must be a valid date in YYYY-MM-DD format.'
            ]);
            exit;
        }

        // Validate Foreign Keys
        // Currency
        $currStmt = $db->prepare("SELECT id FROM currencies WHERE id = :id AND user_id = :userId");
        $currStmt->bindValue(':id', $currencyId, SQLITE3_INTEGER);
        $currStmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
        $currRes = $currStmt->execute()->fetchArray();
        if (!$currRes) {
            echo json_encode([
                'success' => false,
                'title' => 'Invalid currency ID',
                'message' => 'The specified currency does not exist or does not belong to you.'
            ]);
            exit;
        }

        // Category
        if (!categoriesBelongToUser($db, $userId, $categoryIds)) {
            echo json_encode([
                'success' => false,
                'title' => 'Invalid category ID',
                'message' => 'The specified category does not exist or does not belong to you.'
            ]);
            exit;
        }

        // Payer user
        if (!payersBelongToUser($db, $userId, $payerIds)) {
            echo json_encode([
                'success' => false,
                'title' => 'Invalid payer ID',
                'message' => 'The specified household member does not exist or does not belong to you.'
            ]);
            exit;
        }

        requireOwnFolder($db, $userId, $folderId);

        // Payment Method
        if ($paymentMethodId !== null) {
            $paymentMethodId = intval($paymentMethodId);
            $pmStmt = $db->prepare("SELECT id FROM payment_methods WHERE id = :id AND (user_id = :userId OR user_id = 0 OR user_id IS NULL)");
            $pmStmt->bindValue(':id', $paymentMethodId, SQLITE3_INTEGER);
            $pmStmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
            $pmRes = $pmStmt->execute()->fetchArray();
            if (!$pmRes) {
                echo json_encode([
                    'success' => false,
                    'title' => 'Invalid payment method ID',
                    'message' => 'The specified payment method does not exist or does not belong to you.'
                ]);
                exit;
            }
        }

        // Replacement Subscription
        if ($replacementSubscriptionId !== null) {
            $replacementSubscriptionId = intval($replacementSubscriptionId);
            $repStmt = $db->prepare("SELECT id FROM subscriptions WHERE id = :id AND user_id = :userId");
            $repStmt->bindValue(':id', $replacementSubscriptionId, SQLITE3_INTEGER);
            $repStmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
            $repRes = $repStmt->execute()->fetchArray();
            if (!$repRes) {
                $replacementSubscriptionId = null;
            }
        }

        if ($cycle === 5) {
            $autoRenew = 0;
        }

        // Process Logo
        $logo = '';
        $logoWarning = '';
        $logoUrl = $_POST['logo_url'] ?? $_POST['logo-url'] ?? '';
        if ($logoUrl !== "") {
            $resLogo = getLogoFromUrl($logoUrl, '../../images/uploads/logos/', $name, $settings);
            if ($resLogo['success']) {
                $logo = $resLogo['filename'];
            } else {
                $logoWarning = $resLogo['message'];
            }
        } elseif (!empty($_FILES['logo']['name'])) {
            $fileType = mime_content_type($_FILES['logo']['tmp_name']);
            if (strpos($fileType, 'image') !== false) {
                $logo = resizeAndUploadLogo($_FILES['logo'], '../../images/uploads/logos/', $name, $settings);
                if ($logo === "") {
                    $logoWarning = 'Failed to save logo image.';
                }
            }
        }

        [$logoTextColor, $logoVariant] = generateLogoThemeVariant($logo, $removeBackgroundEnabled);

        // Insert
        $sqlInsert = "INSERT INTO subscriptions (
                            name, logo, price, currency_id, next_payment, cycle, frequency, notes,
                            payment_method_id, payer_user_id, category_id, notify, inactive, url,
                            notify_days_before, user_id, cancellation_date, replacement_subscription_id,
                            auto_renew, start_date, logo_text_color, logo_variant, folder_id, trial_end_date
                        ) VALUES (
                            :name, :logo, :price, :currencyId, :nextPayment, :cycle, :frequency, :notes,
                            :paymentMethodId, :payerUserId, :categoryId, :notify, :inactive, :url,
                            :notifyDaysBefore, :userId, :cancellationDate, :replacement_subscription_id,
                            :autoRenew, :startDate, :logoTextColor, :logoVariant, :folderId, :trialEndDate
                        )";
        $stmtInsert = $db->prepare($sqlInsert);
        $stmtInsert->bindParam(':name', $name, SQLITE3_TEXT);
        $stmtInsert->bindParam(':logo', $logo, SQLITE3_TEXT);
        $stmtInsert->bindParam(':logoTextColor', $logoTextColor, SQLITE3_TEXT);
        $stmtInsert->bindParam(':logoVariant', $logoVariant, SQLITE3_TEXT);
        $stmtInsert->bindParam(':price', $price, SQLITE3_FLOAT);
        $stmtInsert->bindParam(':currencyId', $currencyId, SQLITE3_INTEGER);
        $stmtInsert->bindParam(':nextPayment', $nextPayment, SQLITE3_TEXT);
        $stmtInsert->bindParam(':cycle', $cycle, SQLITE3_INTEGER);
        $stmtInsert->bindParam(':frequency', $frequency, SQLITE3_INTEGER);
        $stmtInsert->bindParam(':notes', $notes, SQLITE3_TEXT);
        $stmtInsert->bindParam(':paymentMethodId', $paymentMethodId, SQLITE3_INTEGER);
        $stmtInsert->bindParam(':payerUserId', $payerUserId, SQLITE3_INTEGER);
        $stmtInsert->bindParam(':categoryId', $categoryId, SQLITE3_INTEGER);
        $stmtInsert->bindParam(':notify', $notify, SQLITE3_INTEGER);
        $stmtInsert->bindParam(':inactive', $inactive, SQLITE3_INTEGER);
        $stmtInsert->bindParam(':url', $url, SQLITE3_TEXT);
        $stmtInsert->bindParam(':notifyDaysBefore', $notifyDaysBefore, SQLITE3_INTEGER);
        $stmtInsert->bindParam(':userId', $userId, SQLITE3_INTEGER);
        $stmtInsert->bindParam(':cancellationDate', $cancellationDate, SQLITE3_TEXT);
        $stmtInsert->bindParam(':trialEndDate', $trialEndDate, SQLITE3_TEXT);
        $stmtInsert->bindParam(':replacement_subscription_id', $replacementSubscriptionId, SQLITE3_INTEGER);
        $stmtInsert->bindParam(':autoRenew', $autoRenew, SQLITE3_INTEGER);
        $stmtInsert->bindParam(':startDate', $startDate, SQLITE3_TEXT);
        $stmtInsert->bindParam(':folderId', $folderId, SQLITE3_INTEGER);

        if ($stmtInsert->execute()) {
            $newSubscriptionId = $db->lastInsertRowID();
            saveSubscriptionPayers($db, $newSubscriptionId, $payerIds);
            saveSubscriptionCategories($db, $newSubscriptionId, $categoryIds);
            // The defaulted start date (today) says nothing about the billing day.
            wallos_save_anchor_date($db, $newSubscriptionId, null, $_POST['start_date'] ?? null);
            $addResponse = [
                'success' => true,
                'title' => 'Subscription added',
                'subscriptionId' => $newSubscriptionId,
                'message' => 'Subscription added successfully.'
            ];
            if ($logoWarning !== '') {
                $addResponse['logo_warning'] = $logoWarning;
            }
            echo json_encode($addResponse);
        } else {
            echo json_encode([
                'success' => false,
                'title' => 'Database error',
                'message' => 'Failed to add subscription: ' . $db->lastErrorMsg()
            ]);
        }
        break;

    case 'edit':
        $subscriptionId = $_POST['subscriptionId'] ?? $_POST['id'] ?? $_POST['subscription_id'] ?? null;
        if (!$subscriptionId) {
            echo json_encode([
                'success' => false,
                'title' => 'Missing parameter',
                'message' => 'Parameter "id" (or "subscriptionId") is required.'
            ]);
            exit;
        }
        $subscriptionId = intval($subscriptionId);

        // Fetch current subscription
        $subSql = "SELECT * FROM subscriptions WHERE id = :subId AND user_id = :userId";
        $subStmt = $db->prepare($subSql);
        $subStmt->bindValue(':subId', $subscriptionId, SQLITE3_INTEGER);
        $subStmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
        $subResult = $subStmt->execute();
        $subscription = $subResult->fetchArray(SQLITE3_ASSOC);

        if (!$subscription) {
            echo json_encode([
                'success' => false,
                'title' => 'Subscription not found',
                'message' => 'Subscription not found or does not belong to you.'
            ]);
            exit;
        }

        // Merge existing values with incoming POST parameters
        $name = isset($_POST['name']) ? validate($_POST['name']) : $subscription['name'];
        $price = isset($_POST['price']) ? floatval($_POST['price']) : $subscription['price'];
        $currencyId = isset($_POST['currency_id']) ? intval($_POST['currency_id']) : $subscription['currency_id'];
        $cycle = $_POST['cycle'] ?? $subscription['cycle'];
        $frequency = validate_frequency($cycle, 5, 5)
            ? 1 : ($_POST['frequency'] ?? $subscription['frequency']);
        if (!validate_frequency($frequency)) {
            echo json_encode(['success' => false, 'title' => 'Invalid parameter',
                'message' => 'Parameter "frequency" must be an integer between 1 and 366.']);
            exit;
        }
        $frequency = (int)$frequency;

        $cycle = $_POST['cycle'] ?? $subscription['cycle'];
        $cycle = validate_frequency($cycle, 1, 5) ? (int)$cycle : 0;
        $nextPayment = isset($_POST['next_payment']) ? $_POST['next_payment'] : $subscription['next_payment'];
        
        $autoRenew = $subscription['auto_renew'];
        if (isset($_POST['auto_renew'])) {
            $autoRenew = ($_POST['auto_renew'] === '0' || $_POST['auto_renew'] === 0) ? 0 : 1;
        }
        
        $startDate = isset($_POST['start_date']) ? $_POST['start_date'] : $subscription['start_date'];
        
        $paymentMethodId = $subscription['payment_method_id'];
        if (isset($_POST['payment_method_id'])) {
            $paymentMethodId = $_POST['payment_method_id'] === '' ? null : intval($_POST['payment_method_id']);
        }

        // null means the payers were not sent and stay as they are
        $payerIds = null;
        $payerUserId = $subscription['payer_user_id'];
        if (isset($_POST['payer_user_id'])) {
            $payerIds = parsePayerIds($_POST['payer_user_id']);
            $payerUserId = $payerIds[0] ?? null;
        }

        // null means the categories were not sent and stay as they are
        $categoryIds = null;
        $categoryId = $subscription['category_id'];
        if (isset($_POST['category_id'])) {
            $categoryIds = withoutNoCategory($db, $userId, parsePayerIds($_POST['category_id']));
            $categoryId = $categoryIds[0] ?? null;
        }

        $folderId = $subscription['folder_id'];
        if (isset($_POST['folder_id'])) {
            $folderId = intval($_POST['folder_id']) ?: null;
            requireOwnFolder($db, $userId, $folderId);
        }

        $notes = isset($_POST['notes']) ? validate_markdown($_POST['notes']) : $subscription['notes'];
        $url = isset($_POST['url']) ? validate($_POST['url']) : $subscription['url'];

        $notify = $subscription['notify'];
        if (isset($_POST['notify']) || isset($_POST['notifications'])) {
            $valNotify = $_POST['notify'] ?? $_POST['notifications'];
            $notify = ($valNotify === '1' || $valNotify === 1) ? 1 : 0;
        }

        $notifyDaysBefore = $subscription['notify_days_before'];
        if (isset($_POST['notify_days_before'])) {
            $notifyDaysBefore = $_POST['notify_days_before'] === '' ? null : intval($_POST['notify_days_before']);
        }

        $inactive = $subscription['inactive'];
        if (isset($_POST['inactive'])) {
            $inactive = ($_POST['inactive'] === '1' || $_POST['inactive'] === 1) ? 1 : 0;
        }

        $cancellationDate = $subscription['cancellation_date'];
        if (isset($_POST['cancellation_date'])) {
            $cancellationDate = $_POST['cancellation_date'] === '' ? null : $_POST['cancellation_date'];
        }
        $trialEndDate = (int) $cycle === 5 ? null : (($_POST['trial_end_date'] ?? $subscription['trial_end_date']) ?: null);

        $replacementSubscriptionId = $subscription['replacement_subscription_id'];
        if (isset($_POST['replacement_subscription_id'])) {
            $replacementSubscriptionId = ($_POST['replacement_subscription_id'] === '' || $_POST['replacement_subscription_id'] === '0' || $_POST['replacement_subscription_id'] === 0) ? null : intval($_POST['replacement_subscription_id']);
        }

        if ($replacementSubscriptionId == 0 || $inactive == 0) {
            $replacementSubscriptionId = null;
        }

        // Validate values
        if (trim($name) === '') {
            echo json_encode([
                'success' => false,
                'title' => 'Invalid name',
                'message' => 'Subscription name cannot be empty.'
            ]);
            exit;
        }

        if (!in_array($cycle, [1, 2, 3, 4, 5], true)) {
            echo json_encode([
                'success' => false,
                'title' => 'Invalid cycle',
                'message' => 'Parameter "cycle" must be 1 (Days), 2 (Weeks), 3 (Months), 4 (Years), or 5 (One-time).'
            ]);
            exit;
        }

        if ($cycle === 5) {
            $autoRenew = 0;
        }

        // Validate Dates
        if (!validateDate($nextPayment)) {
            echo json_encode([
                'success' => false,
                'title' => 'Invalid date',
                'message' => 'Parameter "next_payment" must be a valid date in YYYY-MM-DD format.'
            ]);
            exit;
        }
        if ($startDate && !validateDate($startDate)) {
            echo json_encode([
                'success' => false,
                'title' => 'Invalid date',
                'message' => 'Parameter "start_date" must be a valid date in YYYY-MM-DD format.'
            ]);
            exit;
        }
        if ($trialEndDate !== null && !wallos_valid_trial_end($trialEndDate, $nextPayment)) {
            echo json_encode([
                'success' => false,
                'title' => 'Invalid trial end date',
                'message' => 'Parameter "trial_end_date" must be a valid date in YYYY-MM-DD format, not after "next_payment".'
            ]);
            exit;
        }

        if ($cancellationDate && !validateDate($cancellationDate)) {
            echo json_encode([
                'success' => false,
                'title' => 'Invalid date',
                'message' => 'Parameter "cancellation_date" must be a valid date in YYYY-MM-DD format.'
            ]);
            exit;
        }

        // Validate Foreign Keys
        // Currency
        $currStmt = $db->prepare("SELECT id FROM currencies WHERE id = :id AND user_id = :userId");
        $currStmt->bindValue(':id', $currencyId, SQLITE3_INTEGER);
        $currStmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
        $currRes = $currStmt->execute()->fetchArray();
        if (!$currRes) {
            echo json_encode([
                'success' => false,
                'title' => 'Invalid currency ID',
                'message' => 'The specified currency does not exist or does not belong to you.'
            ]);
            exit;
        }

        // Category
        if ($categoryIds !== null && !categoriesBelongToUser($db, $userId, $categoryIds)) {
            echo json_encode([
                'success' => false,
                'title' => 'Invalid category ID',
                'message' => 'The specified category does not exist or does not belong to you.'
            ]);
            exit;
        }

        // Payer
        if ($payerIds !== null && !payersBelongToUser($db, $userId, $payerIds)) {
            echo json_encode([
                'success' => false,
                'title' => 'Invalid payer ID',
                'message' => 'The specified household member does not exist or does not belong to you.'
            ]);
            exit;
        }

        // Payment Method
        if ($paymentMethodId !== null) {
            $pmStmt = $db->prepare("SELECT id FROM payment_methods WHERE id = :id AND (user_id = :userId OR user_id = 0 OR user_id IS NULL)");
            $pmStmt->bindValue(':id', $paymentMethodId, SQLITE3_INTEGER);
            $pmStmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
            $pmRes = $pmStmt->execute()->fetchArray();
            if (!$pmRes) {
                echo json_encode([
                    'success' => false,
                    'title' => 'Invalid payment method ID',
                    'message' => 'The specified payment method does not exist or does not belong to you.'
                ]);
                exit;
            }
        }

        // Replacement Subscription
        if ($replacementSubscriptionId !== null) {
            if ($replacementSubscriptionId === $subscriptionId) {
                echo json_encode([
                    'success' => false,
                    'title' => 'Invalid replacement ID',
                    'message' => 'A subscription cannot be replaced by itself.'
                ]);
                exit;
            }
            $repStmt = $db->prepare("SELECT id FROM subscriptions WHERE id = :id AND user_id = :userId");
            $repStmt->bindValue(':id', $replacementSubscriptionId, SQLITE3_INTEGER);
            $repStmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
            $repRes = $repStmt->execute()->fetchArray();
            if (!$repRes) {
                $replacementSubscriptionId = null;
            }
        }

        // Process Logo
        $logo = $subscription['logo'];
        $logoTextColor = $subscription['logo_text_color'];
        $logoVariant = $subscription['logo_variant'];
        $logoChanged = false;
        $logoWarning = '';
        $logoUrl = $_POST['logo_url'] ?? $_POST['logo-url'] ?? '';
        if ($logoUrl !== "") {
            $resLogo = getLogoFromUrl($logoUrl, '../../images/uploads/logos/', $name, $settings);
            if ($resLogo['success']) {
                $logo = $resLogo['filename'];
                $logoChanged = true;
            } else {
                $logoWarning = $resLogo['message'];
            }
        } elseif (!empty($_FILES['logo']['name'])) {
            $fileType = mime_content_type($_FILES['logo']['tmp_name']);
            if (strpos($fileType, 'image') !== false) {
                $newLogo = resizeAndUploadLogo($_FILES['logo'], '../../images/uploads/logos/', $name, $settings);
                if ($newLogo !== "") {
                    $logo = $newLogo;
                    $logoChanged = true;
                } else {
                    $logoWarning = 'Failed to save logo image.';
                }
            }
        }

        if (!$logoChanged && $logoUrl === "" && empty($_FILES['logo']['name']) && ($_POST['remove_logo'] ?? '') === '1') {
            $logo = '';
            $logoChanged = true;
        }

        if ($logoChanged) {
            [$logoTextColor, $logoVariant] = generateLogoThemeVariant($logo, $removeBackgroundEnabled);
        }

        // Update
        $sqlUpdate = "UPDATE subscriptions SET
                            name = :name,
                            logo = :logo,
                            logo_text_color = :logoTextColor,
                            logo_variant = :logoVariant,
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
                            notify = :notify,
                            inactive = :inactive,
                            url = :url,
                            notify_days_before = :notifyDaysBefore,
                            cancellation_date = :cancellationDate,
                            trial_end_date = :trialEndDate,
                            replacement_subscription_id = :replacement_subscription_id,
                            folder_id = :folderId
                       WHERE id = :id AND user_id = :userId";

        $stmtUpdate = $db->prepare($sqlUpdate);
        $stmtUpdate->bindParam(':name', $name, SQLITE3_TEXT);
        $stmtUpdate->bindParam(':logo', $logo, SQLITE3_TEXT);
        $stmtUpdate->bindParam(':logoTextColor', $logoTextColor, SQLITE3_TEXT);
        $stmtUpdate->bindParam(':logoVariant', $logoVariant, SQLITE3_TEXT);
        $stmtUpdate->bindParam(':price', $price, SQLITE3_FLOAT);
        $stmtUpdate->bindParam(':currencyId', $currencyId, SQLITE3_INTEGER);
        $stmtUpdate->bindParam(':nextPayment', $nextPayment, SQLITE3_TEXT);
        $stmtUpdate->bindParam(':autoRenew', $autoRenew, SQLITE3_INTEGER);
        $stmtUpdate->bindParam(':startDate', $startDate, SQLITE3_TEXT);
        $stmtUpdate->bindParam(':cycle', $cycle, SQLITE3_INTEGER);
        $stmtUpdate->bindParam(':frequency', $frequency, SQLITE3_INTEGER);
        $stmtUpdate->bindParam(':notes', $notes, SQLITE3_TEXT);
        $stmtUpdate->bindParam(':paymentMethodId', $paymentMethodId, SQLITE3_INTEGER);
        $stmtUpdate->bindParam(':payerUserId', $payerUserId, SQLITE3_INTEGER);
        $stmtUpdate->bindParam(':categoryId', $categoryId, SQLITE3_INTEGER);
        $stmtUpdate->bindParam(':notify', $notify, SQLITE3_INTEGER);
        $stmtUpdate->bindParam(':inactive', $inactive, SQLITE3_INTEGER);
        $stmtUpdate->bindParam(':url', $url, SQLITE3_TEXT);
        $stmtUpdate->bindParam(':notifyDaysBefore', $notifyDaysBefore, SQLITE3_INTEGER);
        $stmtUpdate->bindParam(':cancellationDate', $cancellationDate, SQLITE3_TEXT);
        $stmtUpdate->bindParam(':trialEndDate', $trialEndDate, SQLITE3_TEXT);
        $stmtUpdate->bindParam(':replacement_subscription_id', $replacementSubscriptionId, SQLITE3_INTEGER);
        $stmtUpdate->bindParam(':folderId', $folderId, SQLITE3_INTEGER);
        $stmtUpdate->bindParam(':id', $subscriptionId, SQLITE3_INTEGER);
        $stmtUpdate->bindParam(':userId', $userId, SQLITE3_INTEGER);

        if ($stmtUpdate->execute()) {
            if ($payerIds !== null) {
                saveSubscriptionPayers($db, $subscriptionId, $payerIds);
            }
            if ($categoryIds !== null) {
                saveSubscriptionCategories($db, $subscriptionId, $categoryIds);
            }
            wallos_save_anchor_date($db, $subscriptionId, $subscription['next_payment'], $startDate);
            $updateResponse = [
                'success' => true,
                'title' => 'Subscription updated',
                'message' => 'Subscription updated successfully.'
            ];
            if ($logoWarning !== '') {
                $updateResponse['logo_warning'] = $logoWarning;
            }
            echo json_encode($updateResponse);
        } else {
            echo json_encode([
                'success' => false,
                'title' => 'Database error',
                'message' => 'Failed to update subscription: ' . $db->lastErrorMsg()
            ]);
        }
        break;

    case 'delete':
        $subscriptionId = $_POST['subscriptionId'] ?? $_POST['id'] ?? $_POST['subscription_id'] ?? null;
        if (!$subscriptionId) {
            echo json_encode([
                'success' => false,
                'title' => 'Missing parameter',
                'message' => 'Parameter "id" (or "subscriptionId") is required.'
            ]);
            exit;
        }
        $subscriptionId = intval($subscriptionId);

        // Check ownership
        $checkSql = "SELECT * FROM subscriptions WHERE id = :subId AND user_id = :userId";
        $checkStmt = $db->prepare($checkSql);
        $checkStmt->bindValue(':subId', $subscriptionId, SQLITE3_INTEGER);
        $checkStmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
        $checkResult = $checkStmt->execute();
        $subscription = $checkResult->fetchArray(SQLITE3_ASSOC);

        if (!$subscription) {
            echo json_encode([
                'success' => false,
                'title' => 'Subscription not found',
                'message' => 'Subscription not found or does not belong to you.'
            ]);
            exit;
        }

        // Delete
        $stmtPayers = $db->prepare("DELETE FROM subscription_payers WHERE subscription_id = :subId");
        $stmtPayers->bindParam(':subId', $subscriptionId, SQLITE3_INTEGER);
        $stmtPayers->execute();

        $stmtCategories = $db->prepare("DELETE FROM subscription_categories WHERE subscription_id = :subId");
        $stmtCategories->bindParam(':subId', $subscriptionId, SQLITE3_INTEGER);
        $stmtCategories->execute();

        $sqlDelete = "DELETE FROM subscriptions WHERE id = :subId AND user_id = :userId";
        $stmtDelete = $db->prepare($sqlDelete);
        $stmtDelete->bindParam(':subId', $subscriptionId, SQLITE3_INTEGER);
        $stmtDelete->bindParam(':userId', $userId, SQLITE3_INTEGER);

        if ($stmtDelete->execute()) {
            // Nullify replacement_subscription_id references pointing to this subscription
            $queryCascade = "UPDATE subscriptions SET replacement_subscription_id = NULL WHERE replacement_subscription_id = :subId AND user_id = :userId";
            $stmtCascade = $db->prepare($queryCascade);
            $stmtCascade->bindParam(':subId', $subscriptionId, SQLITE3_INTEGER);
            $stmtCascade->bindParam(':userId', $userId, SQLITE3_INTEGER);
            $stmtCascade->execute();

            echo json_encode([
                'success' => true,
                'title' => 'Subscription deleted',
                'message' => 'Subscription deleted successfully.'
            ]);
        } else {
            echo json_encode([
                'success' => false,
                'title' => 'Database error',
                'message' => 'Failed to delete subscription.'
            ]);
        }
        break;
}

$db->close();
?>
