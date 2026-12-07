<?php
// Start session for admin auth
session_start();

// Check admin authentication


// Set JSON header
header('Content-Type: application/json');

// Fallback function to read JPEG EXIF Orientation without the PHP exif extension
if (!function_exists('fallback_get_jpeg_orientation')) {
    function fallback_get_jpeg_orientation($filename) {
        $fp = @fopen($filename, 'rb');
        if (!$fp) return 1;
        $data = fread($fp, 2);
        if ($data !== "\xFF\xD8") { fclose($fp); return 1; }
        while (!feof($fp)) {
            $marker = fread($fp, 2);
            if (strlen($marker) < 2) break;
            $marker_byte = ord($marker[1]);
            if ($marker_byte === 0xE1) {
                $len_data = fread($fp, 2);
                if (strlen($len_data) < 2) break;
                $len = unpack('n', $len_data)[1];
                $exif_data = fread($fp, $len - 2);
                if (substr($exif_data, 0, 6) === "Exif\0\0") {
                    $tiff_header = substr($exif_data, 6);
                    $endian = substr($tiff_header, 0, 2);
                    $is_big = ($endian === 'MM');
                    if (strlen($tiff_header) >= 8) {
                        $offset = unpack($is_big ? 'N' : 'V', substr($tiff_header, 4, 4))[1];
                        if (strlen($tiff_header) >= $offset + 2) {
                            $num_tags = unpack($is_big ? 'n' : 'v', substr($tiff_header, $offset, 2))[1];
                            $offset += 2;
                            for ($i = 0; $i < $num_tags; $i++) {
                                if (strlen($tiff_header) >= $offset + $i * 12 + 10) {
                                    $tag = unpack($is_big ? 'n' : 'v', substr($tiff_header, $offset + $i * 12, 2))[1];
                                    if ($tag === 0x0112) {
                                        $orientation = unpack($is_big ? 'n' : 'v', substr($tiff_header, $offset + $i * 12 + 8, 2))[1];
                                        fclose($fp);
                                        return $orientation;
                                    }
                                }
                            }
                        }
                    }
                }
                break;
            } else {
                $len_data = fread($fp, 2);
                if (strlen($len_data) < 2) break;
                $len = unpack('n', $len_data)[1];
                fseek($fp, $len - 2, SEEK_CUR);
            }
        }
        fclose($fp);
        return 1;
    }
}

// Extract useful EXIF metadata — uses pure-PHP reader (no exif extension needed)
function extract_exif_meta($filePath, $mimeType) {
    require_once __DIR__ . '/../../includes/exif_reader.php';
    return pure_php_read_exif($filePath);
}

// Move image and fix EXIF orientation for JPEGs
function moveImage($sourcePath, $destinationPath, $mimeType) {
    $log = __DIR__ . '/upload-debug.log';
    file_put_contents($log, "[" . date('H:i:s') . "] Uploading $mimeType\n", FILE_APPEND);
    
    if ($mimeType === 'image/jpeg' || $mimeType === 'image/jpg') {
        $oldMemoryLimit = ini_get('memory_limit');
        $setMem = @ini_set('memory_limit', '1024M'); 
        file_put_contents($log, "  Mem old: $oldMemoryLimit. Set 1024M: " . ($setMem !== false ? "ok" : "fail") . "\n", FILE_APPEND);
        
        $orientation = 1;
        if (function_exists('exif_read_data')) {
            $exif = @exif_read_data($sourcePath);
            if ($exif !== false && isset($exif['Orientation'])) {
                $orientation = $exif['Orientation'];
            }
        } else {
            $orientation = fallback_get_jpeg_orientation($sourcePath);
            file_put_contents($log, "  Using fallback pure-PHP reader\n", FILE_APPEND);
        }
        
        file_put_contents($log, "  Orientation: $orientation\n", FILE_APPEND);
        
        if (!empty($orientation) && $orientation != 1) {
            file_put_contents($log, "  Attempting imagecreatefromjpeg...\n", FILE_APPEND);
            $image = @imagecreatefromjpeg($sourcePath);
            if ($image) {
                file_put_contents($log, "  imagecreatefromjpeg SUCCEEDED\n", FILE_APPEND);
                switch ($orientation) {
                    case 3:
                        $image = imagerotate($image, 180, 0);
                        break;
                    case 6:
                        $image = imagerotate($image, -90, 0);
                        break;
                    case 8:
                        $image = imagerotate($image, 90, 0);
                        break;
                }
                $success = imagejpeg($image, $destinationPath, 95);
                file_put_contents($log, "  imagejpeg save: " . ($success ? "SUCCESS" : "FAIL") . "\n", FILE_APPEND);
                imagedestroy($image);
                @ini_set('memory_limit', $oldMemoryLimit);
                if ($success) return true;
            } else {
                file_put_contents($log, "  imagecreatefromjpeg FAILED (likely out of memory)\n", FILE_APPEND);
            }
        }
        @ini_set('memory_limit', $oldMemoryLimit);
    }
    file_put_contents($log, "  Falling back to move_uploaded_file\n", FILE_APPEND);
    return move_uploaded_file($sourcePath, $destinationPath);
}

// Get gallery ID from POST
if (!isset($_POST['galleryId']) || !isset($_FILES['photos'])) {
    echo json_encode(['success' => false, 'error' => 'Missing gallery ID or photos']);
    exit;
}

require_once __DIR__ . '/../../includes/db.php';

$galleryIdParam = trim((string)($_POST['galleryId'] ?? ''));
$folderParam = trim((string)($_POST['folder'] ?? ''));

$db = null;
$gallery = null;
try {
    $db = getDB();

    $gRow = null;

    // 1. Match by explicit folder if passed
    if ($folderParam !== '') {
        $stmt = $db->prepare("SELECT id, user_id, title, folder, image_count FROM galleries WHERE folder = ? LIMIT 1");
        $stmt->execute([$folderParam]);
        $gRow = $stmt->fetch() ?: null;
    }

    // 2. Match by galleries table (id or folder)
    if (!$gRow && $galleryIdParam !== '') {
        $stmt = $db->prepare("SELECT id, user_id, title, folder, image_count FROM galleries WHERE id = ? OR folder = ? LIMIT 1");
        $stmt->execute([$galleryIdParam, $galleryIdParam]);
        $gRow = $stmt->fetch() ?: null;
    }

    // 3. Match by users table (id or username) and resolve/create their primary gallery
    if (!$gRow && $galleryIdParam !== '') {
        $stmt = $db->prepare("SELECT id, username, folder, image_count, is_protected FROM users WHERE id = ? OR username = ? LIMIT 1");
        $stmt->execute([$galleryIdParam, $galleryIdParam]);
        $uRow = $stmt->fetch();
        if ($uRow) {
            $targetFolder = $folderParam !== '' ? $folderParam : $uRow['folder'];
            $gCheck = $db->prepare("SELECT id, user_id, title, folder, image_count FROM galleries WHERE user_id = ? AND folder = ? LIMIT 1");
            $gCheck->execute([$uRow['id'], $targetFolder]);
            $gRow = $gCheck->fetch() ?: null;

            if (!$gRow && $targetFolder !== '') {
                $gIns = $db->prepare("INSERT INTO galleries (user_id, title, folder, image_count, is_protected) VALUES (?, ?, ?, ?, ?)");
                $gIns->execute([
                    (int)$uRow['id'],
                    'Hauptgalerie',
                    $targetFolder,
                    (int)$uRow['image_count'],
                    (int)$uRow['is_protected']
                ]);
                $gRow = [
                    'id' => (int)$db->lastInsertId(),
                    'user_id' => (int)$uRow['id'],
                    'title' => 'Hauptgalerie',
                    'folder' => $targetFolder,
                    'image_count' => (int)$uRow['image_count']
                ];
            }
        }
    }

    if ($gRow) {
        $uStmt = $db->prepare("SELECT username FROM users WHERE id = ? LIMIT 1");
        $uStmt->execute([$gRow['user_id']]);
        $uName = $uStmt->fetchColumn();
        $gallery = [
            'gallery_id' => (int)$gRow['id'],
            'user_id' => (int)$gRow['user_id'],
            'username' => $uName ?: '',
            'folder' => $gRow['folder'],
            'imageCount' => (int)$gRow['image_count']
        ];
    }
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => 'Database error: ' . $e->getMessage()]);
    exit;
}

if (!$gallery) {
    echo json_encode(['success' => false, 'error' => 'Gallery/User not found in database']);
    exit;
}

// Target directory
$targetDir = __DIR__ . '/../../gallery/assets/' . $gallery['folder'] . '/';
if (!file_exists($targetDir)) {
    if (!@mkdir($targetDir, 0775, true)) {
        echo json_encode(['success' => false, 'error' => 'Failed to create gallery directory. Check permissions.']);
        exit;
    }
}

// Determine next sequential image number from disk files & DB
$existingFiles = 0;
$maxDiskNum = 0;
if (is_dir($targetDir)) {
    foreach (scandir($targetDir) as $f) {
        if ($f === '.' || $f === '..' || $f === '_thumbs') continue;
        if (preg_match('/\.(jpg|jpeg|png|webp|gif)$/i', $f)) {
            $existingFiles++;
            if (preg_match('/^(\d+)\./', $f, $m)) {
                $maxDiskNum = max($maxDiskNum, (int)$m[1]);
            }
        }
    }
}

$maxDbNum = 0;
try {
    $mStmt = $db->prepare("SELECT COALESCE(MAX(image_number), 0) FROM gallery_photos WHERE gallery_id = ?");
    $mStmt->execute([$gallery['gallery_id']]);
    $maxDbNum = (int)$mStmt->fetchColumn();
} catch (Exception $e) {}

$nextNumber = max($existingFiles, $maxDiskNum, $maxDbNum, (int)$gallery['imageCount']);
$uploadedCount = 0;
$errors = [];

// Handle multiple file uploads
$files = $_FILES['photos'];
$fileCount = is_array($files['name']) ? count($files['name']) : 1;

$delPhotoStmt = $db->prepare("DELETE FROM gallery_photos WHERE gallery_id = ? AND image_number = ?");
$insPhotoStmt = $db->prepare("INSERT INTO gallery_photos
    (gallery_id, user_id, filename, image_number, focal_length, aperture, iso, shutter_speed, camera_model, taken_at)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

for ($i = 0; $i < $fileCount; $i++) {
    $err = is_array($files['error']) ? $files['error'][$i] : $files['error'];
    $tmpName = is_array($files['tmp_name']) ? $files['tmp_name'][$i] : $files['tmp_name'];
    $origName = is_array($files['name']) ? $files['name'][$i] : $files['name'];

    if ($err !== UPLOAD_ERR_OK) {
        $errors[] = "File {$origName}: Upload error";
        continue;
    }
    
    // Validate file type
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mimeType = finfo_file($finfo, $tmpName);
    finfo_close($finfo);
    
    $allowedTypes = ['image/jpeg', 'image/png', 'image/jpg', 'image/webp'];
    if (!in_array($mimeType, $allowedTypes)) {
        $errors[] = "File {$origName}: Invalid type (only JPG/PNG/WEBP allowed)";
        continue;
    }
    
    // Determine file extension
    $ext = ($mimeType === 'image/png') ? 'png' : (($mimeType === 'image/webp') ? 'webp' : 'jpg');
    
    // Next unique filename
    do {
        $nextNumber++;
        $newFilename = $nextNumber . '.' . $ext;
        $targetPath = $targetDir . $newFilename;
    } while (file_exists($targetPath));

    // Extract EXIF from temp file before moving
    $exifMeta = extract_exif_meta($tmpName, $mimeType);

    // Move uploaded file
    if (moveImage($tmpName, $targetPath, $mimeType)) {
        @chmod($targetPath, 0666);
        $uploadedCount++;

        // Store per-photo metadata in gallery_photos table with true gallery_id & user_id
        try {
            $delPhotoStmt->execute([$gallery['gallery_id'], $nextNumber]);
            $insPhotoStmt->execute([
                $gallery['gallery_id'],
                $gallery['user_id'],
                $newFilename,
                $nextNumber,
                $exifMeta['focal_length'],
                $exifMeta['aperture'],
                $exifMeta['iso'],
                $exifMeta['shutter_speed'],
                $exifMeta['camera_model'],
                $exifMeta['taken_at']
            ]);
        } catch (Exception $e) {
            $errors[] = "EXIF DB error for {$origName}: " . $e->getMessage();
        }
    } else {
        $errors[] = "File {$origName}: Failed to compress or save";
        $nextNumber--; // Rollback counter
    }
}

// Re-count actual images on disk and update SQL database
$finalDiskCount = 0;
if (is_dir($targetDir)) {
    foreach (scandir($targetDir) as $f) {
        if ($f === '.' || $f === '..' || $f === '_thumbs') continue;
        if (preg_match('/\.(jpg|jpeg|png|webp|gif)$/i', $f)) {
            $finalDiskCount++;
        }
    }
}

try {
    $updGal = $db->prepare("UPDATE galleries SET image_count = ? WHERE id = ?");
    $updGal->execute([$finalDiskCount, $gallery['gallery_id']]);

    $updUsr = $db->prepare("UPDATE users SET image_count = (SELECT COALESCE(SUM(image_count), 0) FROM galleries WHERE user_id = ?) WHERE id = ?");
    $updUsr->execute([$gallery['user_id'], $gallery['user_id']]);

    syncUsersJs($db);
} catch (Exception $e) {
    $errors[] = "Count sync error: " . $e->getMessage();
}

echo json_encode([
    'success' => $uploadedCount > 0,
    'uploaded' => $uploadedCount,
    'newTotal' => $finalDiskCount,
    'error' => ($uploadedCount === 0 && !empty($errors)) ? implode('; ', $errors) : null,
    'errors' => $errors
]);
