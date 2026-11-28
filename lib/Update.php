<?php
declare(strict_types=1);

/**
 * Comprobación y aplicación de actualizaciones desde GitHub.
 *
 * Solo se consulta el repositorio de código. Nunca se descargan bases de datos,
 * usuarios, plantillas ni ningún archivo JSON: el directorio data/ y los .json
 * quedan excluidos explícitamente de la lista blanca.
 */
final class Update
{
    private const REPO = 'https://github.com/X43K/GesKua';
    private const VERSION_URL = 'https://raw.githubusercontent.com/X43K/GesKua/main/version.xk';
    private const TREE_URL = 'https://api.github.com/repos/X43K/GesKua/git/trees/main?recursive=1';
    private const CACHE_KEY = 'geskua_update';
    private const CACHE_TTL = 300;
    private const MAX_FILE = 3000000;
    private const MAX_FILES = 60;
    /** Extensiones de programa o documentación; los datos quedan fuera. */
    private const ALLOWED_EXT = [
        'php', 'js', 'css', 'md', 'xk', 'txt', 'html', 'htm',
        'png', 'webp', 'jpg', 'jpeg', 'svg', 'ico',
    ];

    /** Descarga un recurso HTTPS. Devuelve null si falla o no responde 2xx. */
    private static function fetch(string $url): ?string
    {
        if (!preg_match('#^https://(raw\.githubusercontent\.com|api\.github\.com)/#', $url)) {
            return null;
        }

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_TIMEOUT => 10,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_USERAGENT => 'GesKua-Updater',
                CURLOPT_HTTPHEADER => ['Accept: application/vnd.github+json'],
            ]);
            $body = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_errno($ch);
            curl_close($ch);
            if ($error === 0 && $status >= 200 && $status < 300 && is_string($body)) {
                return $body;
            }
        }

        $context = stream_context_create([
            'http' => [
                'header' => "User-Agent: GesKua-Updater\r\n",
                'timeout' => 10,
                'ignore_errors' => true,
            ],
        ]);
        $body = @file_get_contents($url, false, $context);
        return is_string($body) && $body !== '' ? $body : null;
    }

    /** Extrae «1.261123.4-b26 beta» de la primera línea de version.xk. */
    private static function parseVersionLine(string $raw): string
    {
        foreach (preg_split('/\R/', $raw) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (preg_match('/^(.*?)\s+v?\.?\s*([0-9][0-9A-Za-z.\-]*)\s*(.*)$/i', $line, $m) === 1) {
                $suffix = trim((string)($m[3] ?? ''));
                return trim((string)$m[2] . ($suffix !== '' ? ' ' . $suffix : ''));
            }
            return $line;
        }
        return '';
    }

    /** Partes numéricas de la versión, ignorando sufijos como -b26 o beta. */
    private static function versionParts(string $version): array
    {
        $v = trim($version);
        $v = preg_replace('/\s+beta\s*$/i', '', $v) ?? $v;
        $v = preg_replace('/[+-][0-9A-Za-z.\-]*$/', '', $v) ?? $v;
        $v = preg_replace('/[^0-9.].*$/', '', $v) ?? $v;
        $parts = explode('.', trim($v, '.'));
        $out = [0, 0, 0];
        for ($i = 0; $i < 3 && $i < count($parts); $i++) {
            $out[$i] = (int)$parts[$i];
        }
        return $out;
    }

    private static function isNewer(string $remote, string $local): bool
    {
        $a = self::versionParts($remote);
        $b = self::versionParts($local);
        for ($i = 0; $i < 3; $i++) {
            if ($a[$i] !== $b[$i]) {
                return $a[$i] > $b[$i];
            }
        }
        return false;
    }

    private static function label(string $version): string
    {
        $raw = (string)file_get_contents(__DIR__ . '/version.xk');
        $first = trim((string)(preg_split('/\R/', $raw) ?: [''])[0]);
        $name = preg_match('/^(.*?)\s+v?\.?\s*[0-9]/i', $first, $m) ? trim((string)$m[1]) : 'GesKua';
        return ($name !== '' ? $name : 'GesKua') . ' v.' . $version;
    }

    public static function forget(array &$session): void
    {
        unset($session[self::CACHE_KEY]);
    }

    /** Comprueba si GitHub publica una versión posterior a la instalada. */
    public static function check(string $localVersion, array &$session): array
    {
        $cached = $session[self::CACHE_KEY] ?? null;
        if (is_array($cached)
            && ($cached['local'] ?? '') === $localVersion
            && (int)($cached['checked'] ?? 0) > time() - self::CACHE_TTL
        ) {
            return [
                'ok' => true,
                'available' => (bool)($cached['available'] ?? false),
                'version' => (string)($cached['version'] ?? ''),
                'label' => (string)($cached['label'] ?? ''),
                'url' => self::REPO,
            ];
        }

        $raw = self::fetch(self::VERSION_URL);
        if ($raw === null) {
            $result = [
                'ok' => true, 'available' => false, 'version' => '', 'label' => '',
                'url' => self::REPO, 'error' => 'No se pudo comprobar GitHub.',
            ];
        } else {
            $remote = self::parseVersionLine($raw);
            if ($remote === '') {
                $result = [
                    'ok' => true, 'available' => false, 'version' => '', 'label' => '',
                    'url' => self::REPO, 'error' => 'GitHub no publica una versión válida.',
                ];
            } else {
                $result = [
                    'ok' => true,
                    'available' => self::isNewer($remote, $localVersion),
                    'version' => $remote,
                    'label' => self::label($remote),
                    'url' => self::REPO,
                ];
            }
        }

        $session[self::CACHE_KEY] = [
            'local' => $localVersion,
            'checked' => time(),
            'available' => $result['available'],
            'version' => $result['version'],
            'label' => $result['label'],
        ];
        return $result;
    }

    /**
     * Instala la versión publicada en GitHub. Antes de escribir nada se
     * descargan todos los archivos permitidos a un temporal; data/ y cualquier
     * .json quedan fuera. No se eliminan archivos locales.
     *
     * @return array{ok:bool,available:bool,version:string,updated:int,label?:string}
     */
    public static function apply(string $localVersion): array
    {
        $remoteRaw = self::fetch(self::VERSION_URL);
        $remote = $remoteRaw === null ? '' : self::parseVersionLine($remoteRaw);
        if ($remote === '') {
            throw new RuntimeException('No se pudo leer la versión publicada en GitHub.');
        }
        if (!self::isNewer($remote, $localVersion)) {
            return ['ok' => true, 'available' => false, 'version' => $remote, 'updated' => 0];
        }

        $treeRaw = self::fetch(self::TREE_URL);
        $tree = $treeRaw === null ? null : json_decode($treeRaw, true);
        if (!is_array($tree) || !is_array($tree['tree'] ?? null)) {
            throw new RuntimeException('No se pudo leer el listado de archivos de GitHub.');
        }

        $paths = [];
        foreach ($tree['tree'] as $entry) {
            if (is_array($entry) && ($entry['type'] ?? '') === 'blob' && is_string($entry['path'] ?? null)) {
                $paths[] = (string)$entry['path'];
            }
        }
        // El repositorio puede contener la raíz del proyecto o el prefijo
        // app/geskua/ de un zip subido sin descomprimir en la raíz.
        $prefix = in_array('app/geskua/version.xk', $paths, true) ? 'app/geskua/' : '';

        $files = [];
        foreach ($paths as $path) {
            if ($prefix !== '' && strpos($path, $prefix) !== 0) {
                continue;
            }
            $relative = $prefix === '' ? $path : substr($path, strlen($prefix));
            if ($relative === '' || $relative[0] === '.' || str_contains($relative, '..')
                || preg_match('/[^A-Za-z0-9._\-\/]/', $relative)
            ) {
                continue;
            }
            $lower = strtolower($relative);
            if (str_starts_with($lower, 'data/') || str_contains($lower, '/data/')
                || str_ends_with($lower, '.json')
            ) {
                continue;
            }
            $extension = strtolower((string)pathinfo($relative, PATHINFO_EXTENSION));
            if (!in_array($relative, ['LICENSE'], true) && !in_array($extension, self::ALLOWED_EXT, true)) {
                continue;
            }
            $size = 0;
            foreach ($tree['tree'] as $entry) {
                if (is_array($entry) && ($entry['path'] ?? '') === $path) {
                    $size = (int)($entry['size'] ?? 0);
                    break;
                }
            }
            if ($size > self::MAX_FILE) {
                continue;
            }
            $files[$relative] = $path;
            if (count($files) >= self::MAX_FILES) {
                break;
            }
        }
        if (!isset($files['version.xk'])) {
            throw new RuntimeException('La actualización de GitHub no incluye version.xk.');
        }

        $tmp = sys_get_temp_dir() . '/geskua-update-' . bin2hex(random_bytes(6));
        if (!@mkdir($tmp, 0700)) {
            throw new RuntimeException('No se pudo crear el directorio temporal de actualización.');
        }
        try {
            $downloads = [];
            foreach ($files as $relative => $path) {
                $segments = explode('/', $path);
                $url = 'https://raw.githubusercontent.com/X43K/GesKua/main/'
                    . implode('/', array_map('rawurlencode', $segments));
                $body = self::fetch($url);
                if ($body === null || $body === '' || strlen($body) > self::MAX_FILE) {
                    throw new RuntimeException('No se pudo descargar ' . $relative . '.');
                }
                $local = $tmp . '/' . sha1($relative);
                if (@file_put_contents($local, $body) === false) {
                    throw new RuntimeException('No se pudo preparar ' . $relative . '.');
                }
                $downloads[$relative] = $local;
            }

            $base = realpath(dirname(__DIR__));
            if ($base === false) {
                throw new RuntimeException('No se pudo localizar la instalación.');
            }
            foreach ($downloads as $relative => $local) {
                $target = $base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
                $dir = dirname($target);
                if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
                    throw new RuntimeException('No se pudo crear el directorio de ' . $relative . '.');
                }
                $realDir = realpath($dir);
                if ($realDir === false || strpos($realDir . DIRECTORY_SEPARATOR, $base . DIRECTORY_SEPARATOR) !== 0) {
                    throw new RuntimeException('Ruta de actualización no válida: ' . $relative . '.');
                }
                $pending = $target . '.upd-' . getmypid();
                if (@file_put_contents($pending, file_get_contents($local)) === false || !@rename($pending, $target)) {
                    throw new RuntimeException('No se pudo instalar ' . $relative . '.');
                }
            }
        } finally {
            self::removeTree($tmp);
        }

        self::forget($_SESSION);
        return [
            'ok' => true,
            'available' => true,
            'version' => $remote,
            'label' => self::label($remote),
            'updated' => count($downloads),
        ];
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                self::removeTree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
