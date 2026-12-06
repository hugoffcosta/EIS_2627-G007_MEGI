<?php
/** Validates uploads and reads complete binary files for transactional SQL storage. */
class FileStorage
{
    private const MAX_BYTES = 5 * 1024 * 1024;

    /** Reads an uploaded document without creating a project file. */
    public function readForDatabase(?array $file, string $label, bool $imageOnly = false): ?array
    {
        if ($file === null || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
        if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            throw new InvalidArgumentException("$label: the file could not be uploaded.");
        }
        $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $types = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png'];
        if($imageOnly&&$extension==='pdf')throw new InvalidArgumentException("$label: use a JPG or PNG image.");
        $size = filesize($file['tmp_name']);
        if (!$size || $size > self::MAX_BYTES) throw new InvalidArgumentException("$label: use a non-empty file up to 5 MB.");
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        if (!isset($types[$extension]) || $types[$extension] !== $mime) {
            throw new InvalidArgumentException("$label: use a valid PDF, JPG or PNG file.");
        }
        $content = file_get_contents($file['tmp_name']);
        if ($content === false) throw new RuntimeException("$label: the file could not be read.");
        return ['name' => basename(str_replace('\\', '/', $file['name'])), 'mime_type' => $mime, 'content' => $content];
    }

}
