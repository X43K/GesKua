<?php
declare(strict_types=1);

/**
 * Lee la firma de la aplicación desde version.xk.
 *
 * El archivo tiene dos líneas:
 *   GesKua v.2.261209.2-b26
 *   B174M3 // XaeK
 *
 * La primera contiene el nombre y la versión; la segunda, el creador.
 */
final class Version
{
    /** @return array{name:string,version:string,author:string,raw:string} */
    public static function load(string $file): array
    {
        $info = ['name' => '', 'version' => '', 'author' => '', 'raw' => ''];
        if (!is_file($file) || !is_readable($file)) {
            return $info;
        }

        $raw = (string)file_get_contents($file);
        $info['raw'] = trim($raw);

        $lines = preg_split('/\R/', $raw) ?: [];
        $lines = array_values(array_filter(array_map('trim', $lines), static fn (string $l): bool => $l !== ''));

        $first = $lines[0] ?? '';
        if ($first !== '') {
            // Acepta números clásicos (0.2.1), bloques diarios compactos
            // (1.261130.0, 261129) y su extensión con base (1.261130.0-b26).
            if (preg_match('/^(.*?)\s+v?\.?\s*([0-9][0-9A-Za-z.\-]*)\s*(.*)$/i', $first, $m) === 1) {
                $info['name'] = trim($m[1]);
                $suffix = trim($m[3]);
                $info['version'] = trim($m[2] . ($suffix !== '' ? ' ' . $suffix : ''));
            } else {
                $info['name'] = $first;
            }
        }
        $info['author'] = $lines[1] ?? '';

        return $info;
    }

    /** Línea corta para la firma: «GesKua v.2.261209.2-b26». */
    public static function title(array $info): string
    {
        $name = (string)($info['name'] ?? '');
        $version = (string)($info['version'] ?? '');
        if ($name === '') {
            return (string)($info['raw'] ?? '');
        }
        return $version === '' ? $name : $name . ' v.' . $version;
    }

    /**
     * URL de un recurso estático con sello de versión y fecha de modificación.
     * Así el navegador no reutiliza el JS o el CSS antiguo tras una actualización,
     * aunque el usuario no borre la caché.
     */
    public static function asset(string $path, array $info, string $baseDir): string
    {
        $file = rtrim($baseDir, '/\\') . '/' . ltrim($path, '/');
        $stamp = @filemtime($file) ?: 0;
        $version = (string)($info['version'] ?? '');
        $query = [];
        if ($version !== '') {
            $query[] = 'v=' . rawurlencode($version);
        }
        if ($stamp > 0) {
            $query[] = 'm=' . $stamp;
        }
        return $path . ($query ? '?' . implode('&', $query) : '');
    }
}
