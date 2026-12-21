<?php
declare(strict_types=1);

/**
 * Comprobación y aplicación de actualizaciones desde GitHub.
 *
 * Solo se consulta el repositorio de código. Nunca se descargan bases de datos,
 * usuarios, plantillas ni ningún archivo JSON: el directorio data/ y los .json
 * quedan excluidos explícitamente de la lista blanca. Los archivos .htaccess
 * de cualquier carpeta sí forman parte del programa y se actualizan; el resto
 * de archivos ocultos no.
 */
final class Update
{
    private const REPO = 'https://github.com/X43K/GesKua';
    private const VERSION_URL = 'https://raw.githubusercontent.com/X43K/GesKua/main/version.xk';
    private const TREE_URL = 'https://api.github.com/repos/X43K/GesKua/git/trees/main?recursive=1';
    public const CACHE_KEY = 'geskua_update';

    /** Estado cacheado de la comprobación, sin modificar la sesión. */
    public static function cached(array $session): array
    {
        $cached = $session[self::CACHE_KEY] ?? null;
        return is_array($cached) ? $cached : [];
    }
    /** Una versión recién publicada debe aparecer en menos de un minuto. */
    private const CACHE_TTL = 60;
    /** Los estados de progreso se descartan solos pasados 10 minutos. */
    private const PROGRESS_TTL = 600;
    private const MAX_FILE = 3000000;
    private const MAX_FILES = 60;
    /** Extensiones de programa o documentación; los datos quedan fuera. */
    private const ALLOWED_EXT = [
        'php', 'js', 'css', 'md', 'xk', 'txt', 'html', 'htm',
        'png', 'webp', 'jpg', 'jpeg', 'svg', 'ico',
    ];

    /**
     * Descarga un recurso HTTPS. Devuelve null si falla o no responde 2xx.
     * $timeout limita el tiempo total: la comprobación de versión usa un plazo
     * corto para no dejar esperando a quien solo quiere mirar si hay novedades.
     * Con cURL disponible no se reintenta con streams: duplicaba el peor caso.
     */
    private static function fetch(string $url, int $timeout = 10): ?string
    {
        if (!preg_match('#^https://(raw\.githubusercontent\.com|api\.github\.com)/#', $url)) {
            return null;
        }
        $timeout = max(2, min(20, $timeout));

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_CONNECTTIMEOUT => min(3, $timeout),
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_USERAGENT => 'GesKua-Updater',
                CURLOPT_HTTPHEADER => ['Accept: application/vnd.github+json'],
            ]);
            $body = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_errno($ch);
            curl_close($ch);
            return ($error === 0 && $status >= 200 && $status < 300 && is_string($body) && $body !== '')
                ? $body
                : null;
        }

        $context = stream_context_create([
            'http' => [
                'header' => "User-Agent: GesKua-Updater\r\n",
                'timeout' => $timeout,
                'ignore_errors' => true,
            ],
        ]);
        $body = @file_get_contents($url, false, $context);
        return is_string($body) && $body !== '' ? $body : null;
    }

    /** Añade un sello temporal para no recibir una copia cacheada de GitHub. */
    private static function freshUrl(string $url): string
    {
        return $url . (str_contains($url, '?') ? '&' : '?') . 't=' . time();
    }

    /** Extrae «2.261209.3-b28» de la primera línea de version.xk. */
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

    /**
     * Partes numéricas de la versión. El sufijo de build (-b28) cuenta como
     * cuarta parte: sin él, dos builds de la misma base parecían iguales y el
     * aviso de actualización nunca aparecía. La palabra «beta» se ignora.
     */
    private static function versionParts(string $version): array
    {
        $v = trim($version);
        $v = preg_replace('/\s+beta\s*$/i', '', $v) ?? $v;
        $build = 0;
        if (preg_match('/[-+]b(\d+)/i', $v, $m) === 1) {
            $build = (int)$m[1];
        }
        $v = preg_replace('/[+-][0-9A-Za-z.\-]*$/', '', $v) ?? $v;
        $v = preg_replace('/[^0-9.].*$/', '', $v) ?? $v;
        $parts = explode('.', trim($v, '.'));
        $out = [0, 0, 0, $build];
        for ($i = 0; $i < 3 && $i < count($parts); $i++) {
            $out[$i] = (int)$parts[$i];
        }
        return $out;
    }

    private static function isNewer(string $remote, string $local): bool
    {
        $a = self::versionParts($remote);
        $b = self::versionParts($local);
        for ($i = 0; $i < 4; $i++) {
            if ($a[$i] !== $b[$i]) {
                return $a[$i] > $b[$i];
            }
        }
        return false;
    }

    private static function label(string $version): string
    {
        $raw = (string)@file_get_contents(dirname(__DIR__) . '/version.xk');
        $first = trim((string)(preg_split('/\R/', $raw) ?: [''])[0]);
        $name = preg_match('/^(.*?)\s+v?\.?\s*[0-9]/i', $first, $m) ? trim((string)$m[1]) : 'GesKua';
        return ($name !== '' ? $name : 'GesKua') . ' v.' . $version;
    }

    public static function forget(array &$session): void
    {
        unset($session[self::CACHE_KEY]);
    }

    /** Ruta del archivo de estado de un trabajo; solo acepta hexadecimal. */
    private static function progressFile(string $job): string
    {
        $safe = preg_match('/^[a-f0-9]{12,64}$/i', $job) === 1 ? strtolower($job) : '';
        return $safe === '' ? '' : sys_get_temp_dir() . '/geskua-progress-' . $safe . '.json';
    }

    /** Publica el avance que consulta el navegador mientras se instala. */
    private static function setProgress(
        ?string $job,
        int $percent,
        string $message,
        bool $done = false,
        bool $failed = false
    ): void {
        if ($job === null) {
            return;
        }
        $file = self::progressFile($job);
        if ($file === '') {
            return;
        }
        $data = json_encode([
            'percent' => max(0, min(100, $percent)),
            'message' => $message,
            'done' => $done,
            'failed' => $failed,
            'updated' => time(),
        ], JSON_UNESCAPED_UNICODE);
        if ($data !== false) {
            @file_put_contents($file . '.tmp', $data);
            @rename($file . '.tmp', $file);
        }
    }

    /** Estado de un trabajo. Antes del primer avance devuelve ready=false. */
    public static function progress(string $job): array
    {
        $file = self::progressFile($job);
        if ($file === '') {
            return ['ok' => false, 'error' => 'Trabajo no válido.'];
        }
        // Limpieza de estados abandonados por actualizaciones interrumpidas.
        foreach (glob(sys_get_temp_dir() . '/geskua-progress-*.json') ?: [] as $old) {
            if (is_file($old) && (int)@filemtime($old) < time() - self::PROGRESS_TTL) {
                @unlink($old);
            }
        }
        $raw = @file_get_contents($file);
        $data = $raw === false ? null : json_decode($raw, true);
        if (!is_array($data)) {
            return ['ok' => true, 'ready' => false];
        }
        return [
            'ok' => true,
            'ready' => true,
            'percent' => (int)($data['percent'] ?? 0),
            'message' => (string)($data['message'] ?? ''),
            'done' => (bool)($data['done'] ?? false),
            'failed' => (bool)($data['failed'] ?? false),
        ];
    }

    /**
     * Comprueba si GitHub publica una versión posterior a la instalada.
     * $cache es solo la entrada de caché (no la sesión), para que api.php pueda
     * soltar el cerrojo de sesión mientras se consulta la red.
     */
    public static function check(string $localVersion, array &$cache): array
    {
        if (($cache['local'] ?? '') === $localVersion
            && (int)($cache['checked'] ?? 0) > time() - self::CACHE_TTL
        ) {
            return [
                'ok' => true,
                'available' => (bool)($cache['available'] ?? false),
                'version' => (string)($cache['version'] ?? ''),
                'label' => (string)($cache['label'] ?? ''),
                'url' => self::REPO,
                'cached' => true,
            ];
        }

        $raw = self::fetch(self::freshUrl(self::VERSION_URL), 4);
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

        $cache = [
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
     * .json quedan fuera, mientras que todos los .htaccess sí se instalan. No
     * se eliminan archivos locales. El parámetro $job permite al navegador
     * seguir el avance real de cada fase.
     *
     * @return array{ok:bool,available:bool,version:string,updated:int,label?:string}
     */
    public static function apply(string $localVersion, ?string $job = null): array
    {
        self::setProgress($job, 3, 'Comprobando la versión publicada en GitHub…');
        try {
            $remoteRaw = self::fetch(self::freshUrl(self::VERSION_URL));
            $remote = $remoteRaw === null ? '' : self::parseVersionLine($remoteRaw);
            if ($remote === '') {
                throw new RuntimeException('No se pudo leer la versión publicada en GitHub.');
            }
            if (!self::isNewer($remote, $localVersion)) {
                self::setProgress($job, 100, 'Ya tienes la versión más reciente.', true);
                return ['ok' => true, 'available' => false, 'version' => $remote, 'updated' => 0];
            }

            self::setProgress($job, 12, 'Leyendo el listado de archivos de GitHub…');
            $treeRaw = self::fetch(self::freshUrl(self::TREE_URL));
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
                // Los .htaccess son configuración del servidor y sí deben
                // actualizarse; el resto de archivos ocultos (.gitignore,
                // .DS_Store, etc.) queda fuera.
                $isHtaccess = basename($relative) === '.htaccess';
                if ($relative === '' || (!$isHtaccess && $relative[0] === '.') || str_contains($relative, '..')
                    || preg_match('/[^A-Za-z0-9._\-\/]/', $relative)
                ) {
                    continue;
                }
                $lower = strtolower($relative);
                // data/ y los JSON nunca se actualizan, pero su .htaccess es
                // configuración del servidor y sí debe llegar.
                if (!$isHtaccess && (str_starts_with($lower, 'data/') || str_contains($lower, '/data/')
                    || str_ends_with($lower, '.json'))
                ) {
                    continue;
                }
                $extension = strtolower((string)pathinfo($relative, PATHINFO_EXTENSION));
                if (!$isHtaccess && !in_array($relative, ['LICENSE'], true) && !in_array($extension, self::ALLOWED_EXT, true)) {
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

            self::setProgress($job, 20, 'Preparando la descarga…');
            $tmp = sys_get_temp_dir() . '/geskua-update-' . bin2hex(random_bytes(6));
            if (!@mkdir($tmp, 0700)) {
                throw new RuntimeException('No se pudo crear el directorio temporal de actualización.');
            }
            try {
                $downloads = [];
                $total = count($files);
                $done = 0;
                foreach ($files as $relative => $path) {
                    $done++;
                    self::setProgress(
                        $job,
                        20 + (int)round(55 * $done / $total),
                        'Descargando ' . basename($relative) . " ($done/$total)…"
                    );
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
                self::setProgress($job, 75, 'Instalando los archivos descargados…');
                $total = count($downloads);
                $done = 0;
                foreach ($downloads as $relative => $local) {
                    $done++;
                    self::setProgress(
                        $job,
                        75 + (int)round(23 * $done / $total),
                        'Instalando ' . basename($relative) . " ($done/$total)…"
                    );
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
                    // Que PHP use el archivo nuevo de inmediato aunque OPcache
                    // tenga guardada la versión anterior en memoria.
                    clearstatcache(true, $target);
                    if (function_exists('opcache_invalidate')) {
                        @opcache_invalidate($target, true);
                    }
                }
            } finally {
                self::removeTree($tmp);
            }

            self::forget($_SESSION);
            self::setProgress($job, 100, 'Actualización completada.', true);
            return [
                'ok' => true,
                'available' => true,
                'version' => $remote,
                'label' => self::label($remote),
                'updated' => count($downloads),
            ];
        } catch (Throwable $ex) {
            self::setProgress($job, 0, $ex->getMessage(), true, true);
            throw $ex;
        }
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
