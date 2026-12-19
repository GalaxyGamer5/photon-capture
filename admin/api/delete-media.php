<?php
// admin/api/delete-media.php
header('Content-Type: application/json');

$input = json_decode(file_get_contents('php://input'), true);
if (!isset($input['paths']) || !is_array($input['paths'])) {
    echo json_encode(['success' => false, 'error' => 'No paths provided']);
    exit;
}

$baseDir = realpath(__DIR__ . '/../../') . DIRECTORY_SEPARATOR;
$deleted = 0;
$errors = [];

$affectedGalleryFolders = [];
$deletedGalleryFiles = [];
$affectedPortfolioFiles = [];

foreach ($input['paths'] as $relPath) {
    // Security: strip any directory traversal attempts and ensure path stays within base
    $relPath = ltrim(str_replace('..', '', $relPath), '/\\');
    $fullPath = realpath($baseDir . $relPath);

    // Only allow deletion within gallery/assets or assets/portfolio
    if (!$fullPath || strpos($fullPath, $baseDir) !== 0) {
        $errors[] = "Blocked: $relPath (outside allowed directories)";
        continue;
    }

    $allowed = [
        $baseDir . 'gallery' . DIRECTORY_SEPARATOR . 'assets',
        $baseDir . 'assets' . DIRECTORY_SEPARATOR . 'portfolio'
    ];

    $inAllowed = false;
    foreach ($allowed as $a) {
        if (strpos($fullPath, realpath($a)) === 0) {
            $inAllowed = true;
            break;
        }
    }

    if (!$inAllowed) {
        $errors[] = "Blocked: $relPath (not in allowed directories)";
        continue;
    }

    if (is_file($fullPath)) {
        if (unlink($fullPath)) {
            $deleted++;

            // Also remove cached thumbnails for this file (admin + client proof/clean caches)
            $baseName = basename($fullPath);
            $thumbsDir = dirname($fullPath) . DIRECTORY_SEPARATOR . '_thumbs' . DIRECTORY_SEPARATOR;
            foreach ([$baseName, 'prot_v4_' . $baseName, 'clean_' . $baseName, 'prot_full_v4_' . $baseName, 'preview_2048_' . $baseName] as $tName) {
                if (is_file($thumbsDir . $tName)) {
                    @unlink($thumbsDir . $tName);
                }
            }

            // Track for bulk update
            if (strpos($fullPath, 'gallery' . DIRECTORY_SEPARATOR . 'assets') !== false) {
                $dirPath = dirname($fullPath);
                $affectedGalleryFolders[$dirPath] = true;
                $deletedGalleryFiles[$dirPath][] = $baseName;
            }
            if (strpos($fullPath, 'assets' . DIRECTORY_SEPARATOR . 'portfolio') !== false) {
                $affectedPortfolioFiles[] = basename($fullPath);
            }
        } else {
            $errors[] = "Failed to delete: $relPath";
        }
    } else {
        $errors[] = "Not a file: $relPath";
    }
}


require_once __DIR__ . '/../../includes/db.php';

$db = null;
try {
    $db = getDB();
} catch (Exception $e) {}

// Bulk update gallery users, galleries, and gallery_photos
if (!empty($affectedGalleryFolders)) {
    try {
        foreach (array_keys($affectedGalleryFolders) as $folder) {
            $folderName = basename($folder);
            $galleryRow = null;
            if ($db) {
                $gStmt = $db->prepare("SELECT id, user_id FROM galleries WHERE folder = ? LIMIT 1");
                $gStmt->execute([$folderName]);
                $galleryRow = $gStmt->fetch() ?: null;

                if ($galleryRow && !empty($deletedGalleryFiles[$folder])) {
                    $delPhotoStmt = $db->prepare("DELETE FROM gallery_photos WHERE gallery_id = ? AND filename = ?");
                    foreach ($deletedGalleryFiles[$folder] as $delName) {
                        $delPhotoStmt->execute([(int)$galleryRow['id'], $delName]);
                    }
                }
            }

            $imagesCount = 0;
            if (is_dir($folder)) {
                $filesList = [];
                foreach (scandir($folder) as $file) {
                    if ($file === '.' || $file === '..' || $file === '_thumbs') continue;
                    if (preg_match('/\.(jpg|jpeg|png|webp|gif)$/i', $file)) {
                        $filesList[] = $file;
                    }
                }
                natsort($filesList);
                $filesList = array_values($filesList);

                if ($db && $galleryRow) {
                    $db->beginTransaction();
                }

                $updPhotoStmt = ($db && $galleryRow)
                    ? $db->prepare("UPDATE gallery_photos SET filename = ?, image_number = ? WHERE gallery_id = ? AND filename = ?")
                    : null;

                $counter = 1;
                foreach ($filesList as $file) {
                    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
                    $expectedName = $counter . '.' . $ext;
                    $oldPath = $folder . DIRECTORY_SEPARATOR . $file;
                    $newPath = $folder . DIRECTORY_SEPARATOR . $expectedName;

                    if ($oldPath !== $newPath && strtolower($file) !== $expectedName) {
                        rename($oldPath, $newPath);
                        $thumbsDir = $folder . DIRECTORY_SEPARATOR . '_thumbs';
                        foreach (['', 'prot_v4_', 'clean_', 'prot_full_v4_', 'preview_2048_'] as $prefix) {
                            $oldThumb = $thumbsDir . DIRECTORY_SEPARATOR . $prefix . $file;
                            $newThumb = $thumbsDir . DIRECTORY_SEPARATOR . $prefix . $expectedName;
                            if (is_file($oldThumb)) {
                                rename($oldThumb, $newThumb);
                            }
                        }
                    }

                    if ($updPhotoStmt) {
                        $updPhotoStmt->execute([$expectedName, $counter, (int)$galleryRow['id'], $file]);
                    }

                    $imagesCount++;
                    $counter++;
                }

                if ($db && $galleryRow && $db->inTransaction()) {
                    $db->commit();
                }
            }

            if ($db) {
                if ($galleryRow) {
                    $updGal = $db->prepare("UPDATE galleries SET image_count = ? WHERE id = ?");
                    $updGal->execute([$imagesCount, (int)$galleryRow['id']]);

                    $updUsr = $db->prepare("UPDATE users SET image_count = (SELECT COALESCE(SUM(image_count), 0) FROM galleries WHERE user_id = ?) WHERE id = ?");
                    $updUsr->execute([(int)$galleryRow['user_id'], (int)$galleryRow['user_id']]);
                } else {
                    $stmt = $db->prepare("UPDATE users SET image_count = ? WHERE folder = ?");
                    $stmt->execute([$imagesCount, $folderName]);
                }
            }
        }

        if ($db) {
            syncUsersJs($db);
        }
    } catch (\Throwable $e) {
        if ($db && $db->inTransaction()) {
            $db->rollBack();
        }
        $errors[] = "User/gallery update error: " . $e->getMessage();
    }
}

// Bulk update portfolio
if (!empty($affectedPortfolioFiles)) {
    try {
        if ($db) {
            $placeholders = implode(',', array_fill(0, count($affectedPortfolioFiles), '?'));
            $stmt = $db->prepare("DELETE FROM portfolio WHERE filename IN ($placeholders)");
            $stmt->execute($affectedPortfolioFiles);
        }
    } catch (\Throwable $e) {
        $errors[] = "Portfolio update error: " . $e->getMessage();
    }
}

echo json_encode(['success' => true, 'deleted' => $deleted, 'errors' => $errors]);
