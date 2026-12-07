<?php
// admin/api/delete-user-folder.php
session_start();

header('Content-Type: application/json');
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);

if (!$input || empty($input['folder'])) {
    echo json_encode(['success' => false, 'message' => 'No folder specified']);
    exit;
}

// SECURE THE INPUT: Remove any attempt to navigate up directories (e.g. ../../)
$folder = basename($input['folder']);

if (empty($folder) || $folder === '.' || $folder === '..') {
    echo json_encode(['success' => false, 'message' => 'Invalid folder name']);
    exit;
}

$targetDir = __DIR__ . '/../../gallery/assets/' . $folder;

// Recursive directory deletion function
function deleteDirectory($dir) {
    if (!file_exists($dir)) {
        return true;
    }
    if (!is_dir($dir)) {
        return unlink($dir);
    }
    foreach (scandir($dir) as $item) {
        if ($item == '.' || $item == '..') {
            continue;
        }
        if (!deleteDirectory($dir . DIRECTORY_SEPARATOR . $item)) {
            return false;
        }
    }
    return rmdir($dir);
}

require_once __DIR__ . '/../../includes/db.php';

// Execute the deletion safely
if (file_exists($targetDir) && is_dir($targetDir)) {
    deleteDirectory($targetDir);
}

// Delete user, galleries, and photo metadata from SQL database if matching folder
try {
    $db = getDB();
    $uStmt = $db->prepare("SELECT id FROM users WHERE folder = ? LIMIT 1");
    $uStmt->execute([$folder]);
    $userId = $uStmt->fetchColumn();

    if ($userId) {
        $db->prepare("DELETE FROM gallery_photos WHERE user_id = ?")->execute([$userId]);
        $db->prepare("DELETE FROM galleries WHERE user_id = ?")->execute([$userId]);
        $db->prepare("DELETE FROM users WHERE id = ?")->execute([$userId]);
    } else {
        $gStmt = $db->prepare("SELECT id, user_id FROM galleries WHERE folder = ? LIMIT 1");
        $gStmt->execute([$folder]);
        $gRow = $gStmt->fetch();
        if ($gRow) {
            $db->prepare("DELETE FROM gallery_photos WHERE gallery_id = ?")->execute([(int)$gRow['id']]);
            $db->prepare("DELETE FROM galleries WHERE id = ?")->execute([(int)$gRow['id']]);
            $db->prepare("UPDATE users SET image_count = (SELECT COALESCE(SUM(image_count), 0) FROM galleries WHERE user_id = ?) WHERE id = ?")
               ->execute([(int)$gRow['user_id'], (int)$gRow['user_id']]);
        }
    }
    syncUsersJs($db);
} catch (Exception $e) {}

echo json_encode(['success' => true, 'message' => 'Folder and user deleted']);
