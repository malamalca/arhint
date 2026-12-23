<?php

$foldersArray = [];
foreach ($tasksFolders as $folder) {
    $foldersArray[] = [
        'id' => $folder->id,
        'title' => $folder->display_title,
    ];
}

echo json_encode(['folders' => $foldersArray], JSON_PRETTY_PRINT);
