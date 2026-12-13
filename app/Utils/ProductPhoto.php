<?php

declare(strict_types=1);

namespace App\Utils;

use flight\database\SimplePdo;

/**
 * Photo d'un produit stockée hors du dossier public.
 *
 * Les deux espaces servent les mêmes fichiers (gestion et catalogue client),
 * donc la lecture et les contrôles vivent ici : nom de fichier validé, type
 * MIME vérifié sur le contenu, aucun chemin venu de la requête.
 */
class ProductPhoto
{
    /** @var array<int,string> */
    private const ALLOWED_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    /** @var SimplePdo */
    private $db;

    public function __construct(SimplePdo $db)
    {
        $this->db = $db;
    }

    /** Dossier de stockage des photos. */
    public static function directory(): string
    {
        return dirname(__DIR__, 2) . '/storage/product-photos';
    }

    public static function isValidFilename(?string $filename): bool
    {
        return is_string($filename)
            && preg_match('/\A[a-f0-9]{32}\.(?:jpg|png|webp)\z/D', $filename) === 1;
    }

    /**
     * Contenu et type MIME de la photo d'un produit visible.
     *
     * @return array{content:string,mime:string}|null null si le produit, la
     *         photo ou le fichier manque, ou si le type n'est pas une image
     *         autorisée
     */
    public function read(int $id): ?array
    {
        $row = $this->db->fetchRow(
            'SELECT photo FROM products WHERE id = ? AND deleted_at IS NULL',
            [$id]
        );

        if ($row === null) {
            return null;
        }

        $data = $row->getData();
        $filename = $data['photo'] ?? null;
        $filename = is_string($filename) ? $filename : null;

        if (!self::isValidFilename($filename)) {
            return null;
        }

        $path = self::directory() . '/' . $filename;

        if (!is_file($path)) {
            return null;
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($path);
        $content = file_get_contents($path);

        if (!is_string($mime) || !in_array($mime, self::ALLOWED_TYPES, true) || $content === false) {
            return null;
        }

        return [
            'content' => $content,
            'mime' => $mime,
        ];
    }
}
