<?php
/*
This API Endpoint accepts POST requests only.
Parameters:
- api_key: the API key of the user (required).
- action: add, edit, delete or sort.
- id / folderId: required for edit and delete.
- name: required for add, optional for edit.
- color: optional, #rrggbb.
- ids: for sort, folder IDs in the new order, comma separated or as an array.

Deleting a folder keeps its subscriptions and removes them from the folder.
Returns: success, title, message and, for add, folderId.
*/

require_once '../../includes/connect_endpoint.php';
require_once '../../includes/api_helpers.php';
require_once '../../includes/inputvalidation.php';

header('Content-Type: application/json; charset=UTF-8');

wallos_api_require_post();
$userId = wallos_api_user_id($db, $_POST);

$action = $_POST['action'] ?? '';
if (!in_array($action, ['add', 'edit', 'delete', 'sort'], true)) {
    wallos_api_respond(false, 'Invalid action', ['message' => 'Action must be "add", "edit", "delete" or "sort".']);
}

$color = $_POST['color'] ?? null;
if ($color !== null && !preg_match('/^#[0-9a-fA-F]{6}$/D', $color)) {
    wallos_api_respond(false, 'Invalid color', ['message' => 'Parameter "color" must look like #rrggbb.']);
}

$name = isset($_POST['name']) ? validate($_POST['name']) : null;
if ($name === '') {
    wallos_api_respond(false, 'Invalid name', ['message' => 'Folder name cannot be empty.']);
}

if ($action === 'add') {
    if ($name === null) {
        wallos_api_respond(false, 'Missing parameter', ['message' => 'Parameter "name" is required.']);
    }

    $stmt = $db->prepare('SELECT MAX("order") AS maxOrder FROM folders WHERE user_id = :userId');
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $order = (int) $stmt->execute()->fetchArray(SQLITE3_ASSOC)['maxOrder'] + 1;

    $stmt = $db->prepare('INSERT INTO folders ("name", "color", "order", "user_id") VALUES (:name, :color, :order, :userId)');
    $stmt->bindValue(':name', $name, SQLITE3_TEXT);
    $stmt->bindValue(':color', $color ?? '#657ff1', SQLITE3_TEXT);
    $stmt->bindValue(':order', $order, SQLITE3_INTEGER);
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    if (!$stmt->execute()) {
        wallos_api_respond(false, 'Database error', ['message' => 'Failed to add folder.']);
    }

    wallos_api_respond(true, 'Folder added', ['folderId' => $db->lastInsertRowID(), 'message' => 'Folder added successfully.']);
}

if ($action === 'sort') {
    $ids = $_POST['ids'] ?? [];
    $ids = array_values(array_unique(array_filter(array_map('intval', is_array($ids) ? $ids : explode(',', $ids)))));
    if (!$ids) {
        wallos_api_respond(false, 'Missing parameter', ['message' => 'Parameter "ids" is required.']);
    }

    $stmt = $db->prepare('UPDATE folders SET "order" = :order WHERE id = :id AND user_id = :userId');
    foreach ($ids as $index => $id) {
        $stmt->bindValue(':order', $index + 1, SQLITE3_INTEGER);
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
        $stmt->execute();
        $stmt->reset();
    }

    wallos_api_respond(true, 'Folders sorted', ['message' => 'Sort order saved.']);
}

$folderId = (int) ($_POST['folderId'] ?? $_POST['id'] ?? 0);
$stmt = $db->prepare('SELECT name, color FROM folders WHERE id = :id AND user_id = :userId');
$stmt->bindValue(':id', $folderId, SQLITE3_INTEGER);
$stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
$folder = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
if (!$folder) {
    wallos_api_respond(false, 'Folder not found', ['message' => 'Folder not found or does not belong to you.']);
}

if ($action === 'edit') {
    $stmt = $db->prepare('UPDATE folders SET name = :name, color = :color WHERE id = :id AND user_id = :userId');
    $stmt->bindValue(':name', $name ?? $folder['name'], SQLITE3_TEXT);
    $stmt->bindValue(':color', $color ?? $folder['color'], SQLITE3_TEXT);
} else {
    $detach = $db->prepare('UPDATE subscriptions SET folder_id = NULL WHERE folder_id = :id AND user_id = :userId');
    $detach->bindValue(':id', $folderId, SQLITE3_INTEGER);
    $detach->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $detach->execute();

    $stmt = $db->prepare('DELETE FROM folders WHERE id = :id AND user_id = :userId');
}
$stmt->bindValue(':id', $folderId, SQLITE3_INTEGER);
$stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
if (!$stmt->execute()) {
    wallos_api_respond(false, 'Database error', ['message' => 'Failed to save folder.']);
}

wallos_api_respond(true, $action === 'edit' ? 'Folder updated' : 'Folder deleted', ['message' => 'Done.']);
