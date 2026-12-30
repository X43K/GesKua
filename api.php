<?php
declare(strict_types=1);

ob_start();

require_once __DIR__ . '/lib/Compat.php';
require_once __DIR__ . '/lib/Store.php';
require_once __DIR__ . '/lib/Auth.php';
require_once __DIR__ . '/lib/Version.php';
require_once __DIR__ . '/lib/Update.php';

@ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function respond(array $payload, int $status = 200): never
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($status);
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return $_POST;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : $_POST;
}

function clean(mixed $v, int $max = 500): string
{
    $s = trim((string)$v);
    if (mb_strlen($s, 'UTF-8') > $max) {
        $s = mb_substr($s, 0, $max, 'UTF-8');
    }
    return $s;
}

function monthOk(string $m): bool
{
    return (bool)preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m);
}

/**
 * El mes activo es una preferencia de la sesión: al entrar o al salir vuelve
 * al mes real. Mientras la sesión sigue abierta se conserva lo que el usuario
 * haya elegido en el selector superior.
 */
function resetSessionMonth(Store $store): void
{
    $db = $store->load();
    $month = date('Y-m');
    if (($db['settings']['currentMonth'] ?? '') === $month) {
        return;
    }
    $db['settings']['currentMonth'] = $month;
    $store->write($db);
}

function dateOk(string $d): bool
{
    return (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false;
}

/** Acepta solo imágenes incrustadas y limita el tamaño para no inflar db.json. */
function photoOk(mixed $v): string
{
    $s = (string)$v;
    if ($s === '') {
        return '';
    }
    if (!preg_match('/^data:image\/(jpeg|png|webp);base64,([A-Za-z0-9+\/=\s]+)$/', $s, $m)) {
        return '';
    }
    $raw = base64_decode(preg_replace('/\s+/', '', $m[2]), true);
    if ($raw === false || strlen($raw) > 900000) {
        return '';
    }
    return 'data:image/' . $m[1] . ';base64,' . preg_replace('/\s+/', '', $m[2]);
}

/** Quita de las fichas los combustibles que ya no existen en el catálogo. */
function pruneDriverFuelAuthorizations(array &$db): void
{
    $fuels = Store::vehicleFuels($db);
    foreach ($db['drivers'] as &$driver) {
        $driver['authorizedFuels'] = array_values(array_filter(
            (array)($driver['authorizedFuels'] ?? []),
            static fn($f) => in_array((string)$f, $fuels, true)
        ));
    }
    unset($driver);
}

/** Quita de las líneas los combustibles que ya no están en el catálogo. */
function pruneLineRestrictions(array &$db): void
{
    $fuels = Store::vehicleFuels($db);
    foreach ($db['lines'] as &$line) {
        $line['fuelValues'] = array_values(array_filter(
            (array)($line['fuelValues'] ?? []),
            static fn($f) => in_array((string)$f, $fuels, true)
        ));
        if (($line['fuelMode'] ?? 'all') !== 'all' && empty($line['fuelValues'])) {
            $line['fuelMode'] = 'all';
        }
        // Los tamaños se dejan intactos: se pueden fijar topes aunque todavía
        // no exista una variante con esa medida exacta.
    }
    unset($line);
}

function findIndex(array $rows, callable $fn): ?int
{
    foreach ($rows as $i => $row) {
        if ($fn($row)) {
            return (int)$i;
        }
    }
    return null;
}

/** Prepara un mes para escribir: si está archivado, usa su archivo. */
function monthTarget(Store $store, string $month): array
{
    $db = $store->load();
    if (!$store->isArchived($month)) {
        return [$db, false];
    }
    $archive = $store->readArchive($month);
    $db['assignments'][$month] = (array)($archive['assignments'] ?? []);
    $db['vehicleAssignments'][$month] = (array)($archive['vehicleAssignments'] ?? []);
    return [$db, true];
}

/** Guarda el resultado en db.json o en el archivo del mes cerrado. */
function persistMonth(Store $store, array $db, string $month, bool $archived, array $assignments, array $vehicleAssignments): void
{
    if ($archived) {
        $store->saveArchive($month, $assignments, $vehicleAssignments);
        return;
    }
    $db['assignments'][$month] = $assignments;
    $db['vehicleAssignments'][$month] = $vehicleAssignments;
    $store->write($db);
}

/** Incluye un mes archivado en la respuesta para que el cliente siga viéndolo. */
function attachArchivedMonth(Store $store, array $db, string $month): array
{
    if (!$store->isArchived($month)) {
        return $db;
    }
    $archive = $store->readArchive($month);
    $db['assignments'][$month] = (array)($archive['assignments'] ?? []);
    $db['vehicleAssignments'][$month] = (array)($archive['vehicleAssignments'] ?? []);
    return $db;
}

/** ¿Alguna ausencia toca un mes ya archivado? */
function rangeTouchesArchived(Store $store, string $from, string $to): bool
{
    $fromMonth = substr($from, 0, 7);
    $toMonth = substr($to, 0, 7);
    if ($fromMonth === '' || $toMonth === '' || $fromMonth > $toMonth) {
        return false;
    }
    foreach ($store->archivedMonths() as $month) {
        if ($month >= $fromMonth && $month <= $toMonth) {
            return true;
        }
    }
    return false;
}

try {
    $store = new Store(__DIR__ . '/data');
    $auth = new Auth(__DIR__ . '/data');
    Auth::boot();
    $action = (string)($_GET['action'] ?? '');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $input = $method === 'POST' ? body() : [];
    if (isset($input['action'])) {
        $action = (string)$input['action'];
    }

    $public = ['login', 'session'];
    $user = $auth->currentUser();

    if ($action === 'login') {
        if ($method !== 'POST') {
            respond(['ok' => false, 'error' => 'Método no permitido.'], 405);
        }
        $username = clean($input['username'] ?? '', 80);
        $password = (string)($input['password'] ?? '');
        $logged = $auth->login($username, $password);
        if (!$logged) {
            if ($auth->loginStatus() === 'locked') {
                respond([
                    'ok' => false,
                    'error' => 'Cuenta bloqueada tras 3 intentos fallidos. Contacta con un administrador para desbloquearla.',
                    'locked' => true,
                ], 423);
            }
            respond(['ok' => false, 'error' => 'Usuario o contraseña incorrectos.'], 401);
        }
        // Cada acceso arranca en el mes actual, aunque otro usuario hubiera
        // dejado seleccionado otro mes en su sesión.
        resetSessionMonth($store);
        respond(['ok' => true, 'user' => $logged]);
    }

    if ($action === 'session') {
        respond(['ok' => true, 'user' => $user]);
    }

    if (!$user) {
        respond(['ok' => false, 'error' => 'Sesión no iniciada.', 'auth' => false], 401);
    }

    // Mientras no se cambien las credenciales iniciales solo se permite lo
    // imprescindible para completar ese cambio o cerrar la sesión.
    if (!empty($user['mustChange']) && !in_array($action, ['bootstrap', 'logout', 'changeCredentials'], true)) {
        respond(['ok' => false, 'error' => 'Debes cambiar las credenciales iniciales.', 'mustChange' => true], 403);
    }

    $role = (string)($user['role'] ?? '');
    $canUnlockUsers = in_array($role, ['admin', 'editor'], true);

    // Administradores y superadministradores pueden consultar Usuarios para
    // desbloquear cuentas. Solo el superadministrador gestiona altas, cambios
    // y bajas; el administrador no puede crear, editar ni eliminar usuarios.
    if ($action === 'users' && !$canUnlockUsers) {
        respond(['ok' => false, 'error' => 'Tu cuenta no puede consultar los usuarios.'], 403);
    }
    if ($action === 'unlockUser' && !$canUnlockUsers) {
        respond(['ok' => false, 'error' => 'Tu cuenta no puede desbloquear usuarios.'], 403);
    }
    // La configuración de grupos la pueden preparar superadministrador,
    // administrador y colaborador; el lector solo consulta.
    if ($action === 'saveGroups' && !in_array($role, ['admin', 'editor', 'colaborador'], true)) {
        respond(['ok' => false, 'error' => 'Tu cuenta no puede configurar los grupos.'], 403);
    }
    // La importación del cuadrante en Excel queda reservada a administradores.
    if ($action === 'importSchedule' && !$canUnlockUsers) {
        respond(['ok' => false, 'error' => 'Solo los administradores pueden importar el cuadrante.'], 403);
    }
    if (in_array($action, ['saveUser', 'deleteUser'], true) && $role !== 'admin') {
        respond(['ok' => false, 'error' => 'Solo los superadministradores pueden gestionar usuarios.'], 403);
    }
    if ($action === 'reset') {
        $resetMonth = clean($input['month'] ?? '', 7);
        if ($resetMonth === '' || !monthOk($resetMonth)) {
            if ($role !== 'admin') {
                respond(['ok' => false, 'error' => 'Solo el superadministrador puede restaurar toda la plantilla.'], 403);
            }
        } elseif (!in_array($role, ['admin', 'editor'], true)) {
            respond(['ok' => false, 'error' => 'Solo los administradores pueden limpiar un cuadrante.'], 403);
        }
    }
    // Los meses cerrados y archivados solo los puede tocar un superadministrador.
    $archivedWriteActions = ['saveAssignments', 'importSchedule', 'autoAssign', 'finalizeMonth', 'reset', 'saveFreeDays'];
    if (in_array($action, $archivedWriteActions, true) && $role !== 'admin') {
        $month = clean($input['month'] ?? '', 7);
        if (monthOk($month) && $store->isArchived($month)) {
            respond(['ok' => false, 'error' => 'Este mes está cerrado y archivado; solo el superadministrador puede modificarlo.'], 403);
        }
    }
    if (in_array($action, ['applyUpdate', 'updateProgress'], true) && !$canUnlockUsers) {
        respond(['ok' => false, 'error' => 'Solo los administradores pueden actualizar la aplicación.'], 403);
    }

    // El rol lector solo consulta: se bloquean las escrituras incluso si se
    // llaman directamente a la API, no solo desde los botones de la interfaz.
    $lectorAllowed = ['bootstrap', 'logout', 'changeCredentials', 'session', 'checkUpdate', 'getArchivedMonth'];
    if ((string)($user['role'] ?? '') === 'lector' && !in_array($action, $lectorAllowed, true)) {
        respond(['ok' => false, 'error' => 'Tu cuenta es de solo lectura; no puede modificar datos.'], 403);
    }

    // El colaborador puede preparar los datos y generar cada mes una sola vez.
    // En cuanto ese mes tiene turnos asignados queda bloqueado también por API:
    // no puede editar, limpiar ni volver a autoasignarlo. En Ajustes solo puede
    // cambiar la configuración de grupos; el resto es de solo lectura.
    if ((string)($user['role'] ?? '') === 'colaborador') {
        $collaboratorAllowed = ['bootstrap', 'logout', 'changeCredentials', 'session', 'setCurrentMonth', 'finalizeMonth', 'checkUpdate', 'getArchivedMonth', 'saveGroups'];
        $collaboratorSettingsDenied = ['saveSettings', 'saveHolidays', 'saveNeeds', 'reset'];
        if (in_array($action, $collaboratorSettingsDenied, true)) {
            respond(['ok' => false, 'error' => 'Tu cuenta puede consultar los ajustes y cambiar los grupos, pero no modificar estas reglas.'], 403);
        }
        if (!in_array($action, $collaboratorAllowed, true)) {
            $db = $store->load();
            // Las acciones sobre el cuadrante siempre llevan el mes; las demás
            // (personal, flota, turnos, ausencias) usan el mes activo guardado.
            if (in_array($action, ['saveAssignments', 'autoAssign'], true)) {
                $month = clean($input['month'] ?? '', 7);
            } else {
                // El cliente colaborador envía siempre el mes que está viendo;
                // si no llega, se usa el guardado como alternativa segura.
                $month = clean($input['month'] ?? '', 7);
                if (!monthOk($month)) {
                    $month = clean($db['settings']['currentMonth'] ?? '', 7);
                }
                if (!monthOk($month)) {
                    respond(['ok' => false, 'error' => 'No se pudo determinar el mes activo.'], 400);
                }
            }
            if (!monthOk($month)) {
                respond(['ok' => false, 'error' => 'Mes no válido.'], 400);
            }
            // Un mes autoasignado por el colaborador sigue abierto mientras esté
            // marcado como borrador. Al cerrarlo se pierde ese permiso.
            if (Store::monthHasAssignments($db, $month)
                && empty($db['settings']['draftMonths'][$month])) {
                respond(['ok' => false, 'error' => 'El cuadrante de este mes ya está guardado; no puedes modificarlo.'], 403);
            }
        }
    }

    if ($action === 'bootstrap') {
        $db = $store->load();
        respond([
            'ok' => true,
            'db' => $db,
            'user' => $user,
            'serverTime' => date('c'),
            'seedFile' => 'data/seed.json',
        ]);
    }

    if ($method !== 'POST') {
        respond(['ok' => false, 'error' => 'Método no permitido.'], 405);
    }

    switch ($action) {
        case 'logout': {
            $auth->logout();
            resetSessionMonth($store);
            respond(['ok' => true]);
        }

        case 'changeCredentials': {
            $updated = $auth->changeCredentials(
                (string)$user['id'],
                (string)($input['currentPassword'] ?? ''),
                (string)($input['username'] ?? ''),
                (string)($input['password'] ?? '')
            );
            respond(['ok' => true, 'user' => $updated]);
        }

        case 'checkUpdate': {
            if (!empty($input['force'])) {
                Update::clearCache($_SESSION);
            }
            $local = Version::load(__DIR__ . '/version.xk');
            $cache = Update::cached($_SESSION);
            // Consultar GitHub con la sesión abierta bloquea todas las demás
            // peticiones del mismo usuario (y de otras pestañas) hasta que
            // termine. Se libera antes de salir a la red y se vuelve a abrir
            // solo para guardar el resultado cacheado.
            session_write_close();
            $result = Update::check((string)($local['version'] ?? ''), $cache);
            if (@session_start() && session_status() === PHP_SESSION_ACTIVE) {
                $_SESSION[Update::CACHE_KEY] = $cache;
            }
            respond($result);
        }

        case 'getArchivedMonth': {
            $month = clean($input['month'] ?? '', 7);
            if (!monthOk($month) || !$store->isArchived($month)) {
                respond(['ok' => false, 'error' => 'Mes archivado no encontrado.'], 404);
            }
            $archive = $store->readArchive($month);
            respond([
                'ok' => true,
                'month' => $month,
                'file' => $archive['file'] ?? Store::archiveFileName($month),
                'assignments' => (array)($archive['assignments'] ?? []),
                'vehicleAssignments' => (array)($archive['vehicleAssignments'] ?? []),
                'settings' => (array)($archive['settings'] ?? []),
            ]);
        }

        case 'updateProgress': {
            respond(Update::progress(clean($input['job'] ?? '', 64)));
        }

        case 'applyUpdate': {
            $local = Version::load(__DIR__ . '/version.xk');
            $job = clean($input['job'] ?? '', 64);
            // La sesión se cierra antes de descargar: así las consultas de
            // progreso no quedan esperando a que termine la actualización.
            Update::forget($_SESSION);
            session_write_close();
            try {
                respond(Update::apply((string)($local['version'] ?? ''), $job));
            } catch (Throwable $ex) {
                respond(['ok' => false, 'error' => $ex->getMessage()], 502);
            }
        }

        case 'users': {
            respond(['ok' => true, 'users' => $auth->listUsers()]);
        }

        case 'unlockUser': {
            $unlocked = $auth->unlockUser(clean($input['id'] ?? '', 40), (string)$user['id']);
            respond(['ok' => true, 'user' => $unlocked, 'users' => $auth->listUsers()]);
        }

        case 'saveUser': {
            $data = $input['user'] ?? null;
            if (!is_array($data)) {
                respond(['ok' => false, 'error' => 'Usuario no válido.'], 400);
            }
            $saved = $auth->saveUser($data, (string)$user['id']);
            respond(['ok' => true, 'user' => $saved, 'users' => $auth->listUsers()]);
        }

        case 'deleteUser': {
            $auth->deleteUser(clean($input['id'] ?? '', 40), (string)$user['id']);
            respond(['ok' => true, 'users' => $auth->listUsers()]);
        }

        case 'importSchedule': {
            $month = clean($input['month'] ?? '', 7);
            $changes = $input['changes'] ?? null;
            if (!monthOk($month) || !is_array($changes)) {
                respond(['ok' => false, 'error' => 'Petición no válida.'], 400);
            }
            if (count($changes) > 20000) {
                respond(['ok' => false, 'error' => 'Demasiados cambios en una sola petición.'], 400);
            }
            [$db, $archived] = monthTarget($store, $month);
            $result = Store::resolveAssignmentChanges($db, $month, $changes);
            persistMonth($store, $db, $month, $archived, $result['assignments'], $result['vehicleAssignments']);
            $db = attachArchivedMonth($store, $db, $month);
            respond([
                'ok' => true,
                'saved' => $result['saved'],
                'rejected' => $result['rejected'],
                'reassigned' => $result['reassigned'],
                'db' => $db,
            ]);
        }

        case 'saveAssignments': {
            $month = clean($input['month'] ?? '', 7);
            $changes = $input['changes'] ?? null;
            if (!monthOk($month) || !is_array($changes)) {
                respond(['ok' => false, 'error' => 'Petición no válida.'], 400);
            }
            if (count($changes) > 20000) {
                respond(['ok' => false, 'error' => 'Demasiados cambios en una sola petición.'], 400);
            }
            [$db, $archived] = monthTarget($store, $month);
            $result = Store::resolveAssignmentChanges($db, $month, $changes);
            persistMonth($store, $db, $month, $archived, $result['assignments'], $result['vehicleAssignments']);
            respond([
                'ok' => true,
                'saved' => $result['saved'],
                'rejected' => $result['rejected'],
                'reassigned' => $result['reassigned'],
                'vehicleAssignments' => $result['vehicleAssignments'],
            ]);
        }

        case 'importCsv': {
            $kind = clean($input['kind'] ?? '', 20);
            $rows = $input['rows'] ?? null;
            if (!in_array($kind, ['drivers', 'vehicles', 'shifts', 'lines'], true) || !is_array($rows) || count($rows) > 20000) {
                respond(['ok' => false, 'error' => 'El CSV no es válido o tiene demasiadas filas.'], 400);
            }
            $db = $store->load();
            $result = $kind === 'lines'
                ? Store::applyLineImport($db, array_values($rows))
                : Store::applyCsvImport($db, $kind, array_values($rows), date('Y-m-d'));
            $db = $result['db'];
            $store->write($db);
            respond(['ok' => true, 'db' => $db, 'result' => $result['stats']]);
        }

        case 'saveDriver': {
            $data = $input['driver'] ?? null;
            if (!is_array($data)) {
                respond(['ok' => false, 'error' => 'Conductor no válido.'], 400);
            }
            $db = $store->load();
            $original = clean($input['originalId'] ?? '', 32);
            $catalogFuels = Store::vehicleFuels($db);
            $authorizedFuels = [];
            foreach ((array)($data['authorizedFuels'] ?? []) as $fuel) {
                $fuel = clean($fuel, 30);
                if ($fuel !== '' && in_array($fuel, $catalogFuels, true) && !in_array($fuel, $authorizedFuels, true)) {
                    $authorizedFuels[] = $fuel;
                }
            }
            $driver = [
                'id' => clean($data['id'] ?? '', 32),
                'name' => clean($data['name'] ?? '', 120),
                'firstName' => clean($data['firstName'] ?? '', 60),
                'lastName' => clean($data['lastName'] ?? '', 80),
                'role' => clean($data['role'] ?? 'Conductor', 40) ?: 'Conductor',
                'active' => (bool)($data['active'] ?? true),
                'phone' => clean($data['phone'] ?? '', 40),
                'license' => clean($data['license'] ?? '', 20),
                'since' => clean($data['since'] ?? '', 10),
                'notes' => clean($data['notes'] ?? '', 500),
                'authorizedFuels' => $authorizedFuels,
                'maxVehicleSize' => max(0, min(100, (int)($data['maxVehicleSize'] ?? 0))),
                'allowsArticulated' => !empty($data['allowsArticulated']),
                'turn' => strtoupper(trim((string)($data['turn'] ?? ''))),
                'primaryGroup' => Store::normaliseGroup($data['primaryGroup'] ?? ''),
                'secondaryGroups' => Store::normaliseGroups($data['secondaryGroups'] ?? []),
                'partnerId' => clean($data['partnerId'] ?? '', 32),
                'fixedLine' => preg_match('/^[A-Za-z0-9._-]{1,20}$/', trim((string)($data['fixedLine'] ?? ''))) === 1
                    ? trim((string)($data['fixedLine'] ?? ''))
                    : '',
            ];
            if ($driver['id'] === '' || $driver['name'] === '') {
                respond(['ok' => false, 'error' => 'El IDC y el nombre son obligatorios.'], 400);
            }
            $idx = findIndex($db['drivers'], static fn($d) => (string)$d['id'] === $original && $original !== '');
            $existing = $idx === null ? [] : $db['drivers'][$idx];
            foreach (['inactiveFrom' => '', 'deepInactive' => false, 'lastSeen' => '', 'partnerPendingId' => '', 'partnerBrokenAt' => ''] as $field => $default) {
                $driver[$field] = $existing[$field] ?? $default;
            }
            if (array_key_exists('partnerId', $data) && $driver['partnerId'] !== ''
                && $driver['partnerId'] !== (string)($existing['partnerPendingId'] ?? '')) {
                $driver['partnerPendingId'] = '';
                $driver['partnerBrokenAt'] = '';
            }
            $driver['inactiveFrom'] = $driver['active'] ? '' : ($driver['inactiveFrom'] !== '' ? $driver['inactiveFrom'] : date('Y-m-d'));
            if (!array_key_exists('turn', $data)) {
                $driver['turn'] = (string)($existing['turn'] ?? '');
            }
            if (!array_key_exists('primaryGroup', $data)) {
                $driver['primaryGroup'] = Store::normaliseGroup($existing['primaryGroup'] ?? '');
            }
            if (!array_key_exists('secondaryGroups', $data)) {
                $driver['secondaryGroups'] = Store::normaliseGroups($existing['secondaryGroups'] ?? []);
            }
            if (!array_key_exists('partnerId', $data)) {
                $driver['partnerId'] = (string)($existing['partnerId'] ?? '');
            }
            if (!array_key_exists('fixedLine', $data)) {
                $driver['fixedLine'] = (string)($existing['fixedLine'] ?? '');
            }
            // Una pareja no puede mezclar dos grupos distintos. Se comprueba
            // solo al elegir un compañero nuevo: si se cambia el grupo de una
            // pareja ya formada, el compañero hereda el grupo al sincronizar.
            $partnerChanged = $driver['partnerId'] !== (string)($existing['partnerId'] ?? '');
            if ($driver['partnerId'] !== '' && $partnerChanged) {
                $ownGroup = Store::normaliseGroup($driver['primaryGroup'] ?? '');
                $partnerGroup = '';
                foreach ($db['drivers'] as $candidate) {
                    if ((string)($candidate['id'] ?? '') === $driver['partnerId']) {
                        $partnerGroup = Store::normaliseGroup($candidate['primaryGroup'] ?? '');
                        break;
                    }
                }
                if ($ownGroup !== '' && $partnerGroup !== '' && $ownGroup !== $partnerGroup) {
                    respond(['ok' => false, 'error' => 'Un conductor no puede ser pareja de otro de diferente grupo.'], 400);
                }
            }
            if ($idx !== null && $driver['id'] !== $original) {
                // Renombrado: actualiza también las asignaciones.
                foreach ($db['assignments'] as $month => $rows) {
                    $newRows = [];
                    foreach ($rows as $k => $v) {
                        [$did, $date] = array_pad(explode('|', (string)$k, 2), 2, '');
                        $newRows[($did === $original ? $driver['id'] : $did) . '|' . $date] = $v;
                    }
                    $db['assignments'][$month] = $newRows;
                }
                foreach ($db['absences'] as &$a) {
                    if ((string)($a['driverId'] ?? '') === $original) {
                        $a['driverId'] = $driver['id'];
                    }
                }
                unset($a);
                foreach ($db['drivers'] as &$other) {
                    if ((string)($other['partnerId'] ?? '') === $original) {
                        $other['partnerId'] = $driver['id'];
                    }
                }
                unset($other);
            }
            if ($idx === null) {
                $db['drivers'][] = $driver;
            } else {
                $db['drivers'][$idx] = $driver;
            }
            $db = Store::setDriverPairing($db, $driver['id'], $driver['turn'], $driver['partnerId']);
            Store::syncPartnerFixedLines($db, $driver['id']);
            Store::normalisePairings($db);
            $store->write($db);
            respond(['ok' => true, 'db' => $db]);
        }

        case 'saveDriverPairing': {
            $driverId = clean($input['driverId'] ?? '', 32);
            $turn = strtoupper(trim((string)($input['turn'] ?? '')));
            $partnerId = clean($input['partnerId'] ?? '', 32);
            $db = $store->load();
            $exists = false;
            $partnerExists = $partnerId === '';
            foreach ($db['drivers'] as $candidate) {
                $candidateId = (string)($candidate['id'] ?? '');
                if ($candidateId === $driverId) {
                    $exists = true;
                }
                if ($candidateId === $partnerId && $partnerId !== $driverId) {
                    $partnerExists = true;
                }
            }
            if (!$exists) {
                respond(['ok' => false, 'error' => 'Conductor no encontrado.'], 404);
            }
            if (!$partnerExists) {
                respond(['ok' => false, 'error' => 'El compañero indicado no es válido.'], 400);
            }
            // Una pareja no puede mezclar dos grupos distintos. Un conductor
            // sin grupo sí puede emparejarse: hereda el del compañero.
            if ($partnerId !== '') {
                $driverGroup = '';
                $partnerGroup = '';
                foreach ($db['drivers'] as $candidate) {
                    $candidateId = (string)($candidate['id'] ?? '');
                    if ($candidateId === $driverId) {
                        $driverGroup = Store::normaliseGroup($candidate['primaryGroup'] ?? '');
                    } elseif ($candidateId === $partnerId) {
                        $partnerGroup = Store::normaliseGroup($candidate['primaryGroup'] ?? '');
                    }
                }
                if ($driverGroup !== '' && $partnerGroup !== '' && $driverGroup !== $partnerGroup) {
                    respond(['ok' => false, 'error' => 'Un conductor no puede ser pareja de otro de diferente grupo.'], 400);
                }
            }
            foreach ($db['drivers'] as &$driver) {
                if ((string)($driver['id'] ?? '') === $driverId) {
                    $driver['partnerPendingId'] = '';
                    $driver['partnerBrokenAt'] = '';
                }
            }
            unset($driver);
            $db = Store::setDriverPairing($db, $driverId, $turn, $partnerId);
            Store::normalisePairings($db);
            $store->write($db);
            respond(['ok' => true, 'db' => $db]);
        }

        case 'deleteDriver': {
            $id = clean($input['id'] ?? '', 32);
            $db = $store->load();
            Store::breakPairingsFor($db, $id, date('Y-m-d'));
            $db['drivers'] = array_values(array_filter($db['drivers'], static fn($d) => (string)$d['id'] !== $id));
            $db['absences'] = array_values(array_filter($db['absences'], static fn($a) => (string)$a['driverId'] !== $id));
            foreach ($db['assignments'] as $month => $rows) {
                foreach (array_keys($rows) as $k) {
                    if (str_starts_with((string)$k, $id . '|')) {
                        unset($rows[$k]);
                    }
                }
                $db['assignments'][$month] = $rows;
            }
            $store->write($db);
            respond(['ok' => true, 'db' => $db]);
        }

        case 'saveVehicle': {
            $data = $input['vehicle'] ?? null;
            if (!is_array($data)) {
                respond(['ok' => false, 'error' => 'Vehículo no válido.'], 400);
            }
            $db = $store->load();
            $original = clean($input['originalId'] ?? '', 32);

            $typeId = clean($data['typeId'] ?? '', 40);
            if ($typeId !== '' && !Store::findVehicleSubtype($db, $typeId)) {
                $typeId = '';
            }
            $model = clean($data['model'] ?? '', 80);
            $kind = clean($data['kind'] ?? 'urbano', 30);
            if ($typeId !== '') {
                $type = Store::findVehicleTypeOfSubtype($db, $typeId);
                $variant = Store::findVehicleSubtype($db, $typeId);
                if ($type) {
                    $model = trim((string)($type['brand'] ?? '') . ' ' . (string)($type['model'] ?? ''));
                }
                $size = strtolower((string)($variant['size'] ?? ''));
                if (str_contains($size, 'micro')) {
                    $kind = 'microbús';
                } elseif (preg_match('/(18|20|24)\s*m/', $size)) {
                    $kind = 'articulado';
                } else {
                    $kind = 'urbano';
                }
            }

            $vehicle = [
                'id' => clean($data['id'] ?? '', 32),
                'plate' => clean($data['plate'] ?? '', 20),
                'model' => $model,
                'kind' => $kind,
                'typeId' => $typeId,
                'photo' => photoOk($data['photo'] ?? ''),
                'status' => in_array($data['status'] ?? 'disponible', ['disponible', 'taller', 'reserva'], true) ? $data['status'] : 'disponible',
                'km' => max(0, (int)($data['km'] ?? 0)),
                'since' => clean($data['since'] ?? '', 10),
                'notes' => clean($data['notes'] ?? '', 500),
                'primaryGroup' => Store::normaliseGroup($data['primaryGroup'] ?? ''),
                'secondaryGroups' => Store::normaliseGroups($data['secondaryGroups'] ?? []),
            ];
            if ($vehicle['id'] === '') {
                respond(['ok' => false, 'error' => 'El número de bus es obligatorio.'], 400);
            }
            $idx = findIndex($db['vehicles'], static fn($v) => (string)$v['id'] === $original && $original !== '');
            $existing = $idx === null ? [] : $db['vehicles'][$idx];
            foreach (['active' => true, 'inactiveFrom' => '', 'deepInactive' => false, 'lastSeen' => ''] as $field => $default) {
                $vehicle[$field] = $existing[$field] ?? $default;
            }
            if (!array_key_exists('primaryGroup', $data)) {
                $vehicle['primaryGroup'] = Store::normaliseGroup($existing['primaryGroup'] ?? '');
            }
            if (!array_key_exists('secondaryGroups', $data)) {
                $vehicle['secondaryGroups'] = Store::normaliseGroups($existing['secondaryGroups'] ?? []);
            }
            if ($idx === null) {
                $db['vehicles'][] = $vehicle;
            } else {
                $db['vehicles'][$idx] = $vehicle;
            }
            $store->write($db);
            respond(['ok' => true, 'db' => $db]);
        }

        case 'deleteVehicle': {
            $id = clean($input['id'] ?? '', 32);
            $db = $store->load();
            $db['vehicles'] = array_values(array_filter($db['vehicles'], static fn($v) => (string)$v['id'] !== $id));
            $store->write($db);
            respond(['ok' => true, 'db' => $db]);
        }

        case 'saveLine': {
            $code = strtoupper(preg_replace('/\s+/', '', clean($input['code'] ?? '', 20)));
            $data = $input['line'] ?? null;
            if ($code === '' || !is_array($data)) {
                respond(['ok' => false, 'error' => 'Línea no válida.'], 400);
            }
            $db = $store->load();
            $idx = findIndex($db['lines'], static fn($l) => (string)($l['code'] ?? '') === $code);
            if ($idx === null) {
                // Alta de línea: el código debe ser algo como L20, C12 o P5.
                if (!preg_match('/^[A-Z][A-Z0-9]*$/', $code)) {
                    respond(['ok' => false, 'error' => 'Código de línea no válido.'], 400);
                }
                $num = (string)preg_replace('/^[A-Z]+/', '', $code);
                $prefix = $code[0];
                $defaultName = $prefix === 'C' ? 'Circular ' . $num
                    : ($prefix === 'P' ? 'Periférica ' . $num : 'Línea ' . $num);
                $db['lines'][] = [
                    'code' => $code,
                    'name' => $defaultName,
                    'color' => '#64748b',
                    'fuelMode' => 'all',
                    'fuelValues' => [],
                    'sizeMode' => 'all',
                    'sizeValues' => [],
                    'maxSize' => 0,
                    'primaryGroup' => '',
                    'secondaryGroups' => [],
                ];
                $idx = count($db['lines']) - 1;
            }
            $catalogFuels = Store::vehicleFuels($db);
            $fuelMode = (string)($data['fuelMode'] ?? 'all');
            if (!in_array($fuelMode, ['all', 'only', 'deny'], true)) {
                $fuelMode = 'all';
            }
            $fuelValues = [];
            foreach ((array)($data['fuelValues'] ?? []) as $fuel) {
                $fuel = clean($fuel, 30);
                if ($fuel !== '' && in_array($fuel, $catalogFuels, true) && !in_array($fuel, $fuelValues, true)) {
                    $fuelValues[] = $fuel;
                }
            }
            if ($fuelMode !== 'all' && !$fuelValues) {
                $fuelMode = 'all';
            }
            $sizeMode = (string)($data['sizeMode'] ?? 'all');
            if (!in_array($sizeMode, ['all', 'only', 'max'], true)) {
                $sizeMode = 'all';
            }
            $sizeValues = [];
            foreach ((array)($data['sizeValues'] ?? []) as $n) {
                $n = (int)$n;
                if ($n > 0 && $n <= 100 && !in_array($n, $sizeValues, true)) {
                    $sizeValues[] = $n;
                }
            }
            if ($sizeMode === 'only' && !$sizeValues) {
                $sizeMode = 'all';
            }
            $maxSize = max(0, min(100, (int)($data['maxSize'] ?? 0)));
            if ($sizeMode === 'max' && $maxSize === 0) {
                $sizeMode = 'all';
            }
            $color = clean($data['color'] ?? $db['lines'][$idx]['color'] ?? '#64748b', 20);
            if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
                $color = '#64748b';
            }
            $db['lines'][$idx]['name'] = clean($data['name'] ?? $db['lines'][$idx]['name'] ?? '', 80);
            $db['lines'][$idx]['color'] = $color;
            $db['lines'][$idx]['fuelMode'] = $fuelMode;
            $db['lines'][$idx]['fuelValues'] = $fuelValues;
            $db['lines'][$idx]['sizeMode'] = $sizeMode;
            $db['lines'][$idx]['sizeValues'] = $sizeValues;
            $db['lines'][$idx]['maxSize'] = $maxSize;
            $db['lines'][$idx]['primaryGroup'] = Store::normaliseGroup($data['primaryGroup'] ?? ($db['lines'][$idx]['primaryGroup'] ?? ''));
            $db['lines'][$idx]['secondaryGroups'] = Store::normaliseGroups($data['secondaryGroups'] ?? ($db['lines'][$idx]['secondaryGroups'] ?? []));
            $store->write($db);
            respond(['ok' => true, 'line' => $db['lines'][$idx], 'db' => $db]);
        }

        case 'deleteLine': {
            $code = strtoupper(preg_replace('/\s+/', '', clean($input['code'] ?? '', 20)));
            $db = $store->load();
            $idx = findIndex($db['lines'], static fn($l) => (string)($l['code'] ?? '') === $code);
            if ($idx === null) {
                respond(['ok' => false, 'error' => 'La línea ya no existe.'], 404);
            }
            // No se puede borrar una línea que todavía usan turnos o variantes.
            foreach ($db['shifts'] as $shift) {
                if ((string)($shift['line'] ?? '') === $code) {
                    respond(['ok' => false, 'error' => 'No se puede eliminar: hay turnos que usan esta línea.'], 400);
                }
                foreach (Store::DAY_KINDS as $kind) {
                    $variant = $shift['variants'][$kind] ?? null;
                    if (is_array($variant) && (string)($variant['line'] ?? '') === $code) {
                        respond(['ok' => false, 'error' => 'No se puede eliminar: hay turnos que usan esta línea.'], 400);
                    }
                }
            }
            array_splice($db['lines'], $idx, 1);
            $store->write($db);
            respond(['ok' => true, 'db' => $db]);
        }

        case 'saveVehicleType': {
            $data = $input['type'] ?? null;
            if (!is_array($data)) {
                respond(['ok' => false, 'error' => 'Modelo no válido.'], 400);
            }
            $brand = clean($data['brand'] ?? '', 60);
            $model = clean($data['model'] ?? '', 60);
            if ($brand === '' && $model === '') {
                respond(['ok' => false, 'error' => 'Indica al menos la marca o el modelo.'], 400);
            }
            $db = $store->load();
            $id = clean($data['id'] ?? '', 40);
            $idx = $id !== '' ? findIndex($db['vehicleTypes'], static fn($t) => (string)($t['id'] ?? '') === $id) : null;
            $type = [
                'id' => $idx !== null ? $id : ('vt_' . bin2hex(random_bytes(5))),
                'brand' => $brand,
                'model' => $model,
                'name' => trim($brand . ' ' . $model),
                'description' => clean($data['description'] ?? '', 200),
                'active' => array_key_exists('active', $data) ? !empty($data['active']) : true,
                'variants' => $idx !== null && is_array($db['vehicleTypes'][$idx]['variants'] ?? null)
                    ? $db['vehicleTypes'][$idx]['variants']
                    : [],
            ];
            if ($idx === null) {
                $db['vehicleTypes'][] = $type;
            } else {
                $db['vehicleTypes'][$idx] = $type;
            }
            usort($db['vehicleTypes'], static fn($a, $b) => strcmp((string)($a['name'] ?? ''), (string)($b['name'] ?? '')));
            $store->write($db);
            respond(['ok' => true, 'type' => $type, 'db' => $db]);
        }

        case 'deleteVehicleType': {
            $id = clean($input['id'] ?? '', 40);
            $db = $store->load();
            $variantIds = [];
            foreach ($db['vehicleTypes'] ?? [] as $type) {
                if ((string)($type['id'] ?? '') !== $id) {
                    continue;
                }
                foreach ($type['variants'] ?? [] as $variant) {
                    $variantIds[(string)($variant['id'] ?? '')] = true;
                }
            }
            $db['vehicleTypes'] = array_values(array_filter(
                $db['vehicleTypes'],
                static fn($t) => (string)($t['id'] ?? '') !== $id
            ));
            foreach ($db['vehicles'] as &$vehicle) {
                if (isset($variantIds[(string)($vehicle['typeId'] ?? '')])) {
                    $vehicle['typeId'] = '';
                }
            }
            unset($vehicle);
            pruneDriverFuelAuthorizations($db);
            pruneLineRestrictions($db);
            $store->write($db);
            respond(['ok' => true, 'db' => $db]);
        }

        case 'saveVehicleSubtype': {
            $data = $input['subtype'] ?? null;
            if (!is_array($data)) {
                respond(['ok' => false, 'error' => 'Variante no válida.'], 400);
            }
            $typeId = clean($data['typeId'] ?? '', 40);
            $size = clean($data['size'] ?? '', 20);
            $fuel = clean($data['fuel'] ?? '', 30);
            if ($typeId === '' || ($size === '' && $fuel === '')) {
                respond(['ok' => false, 'error' => 'Indica el tamaño o el combustible.'], 400);
            }
            $db = $store->load();
            $typeIdx = findIndex($db['vehicleTypes'], static fn($t) => (string)($t['id'] ?? '') === $typeId);
            if ($typeIdx === null) {
                respond(['ok' => false, 'error' => 'El modelo ya no existe.'], 404);
            }
            $variants = is_array($db['vehicleTypes'][$typeIdx]['variants'] ?? null) ? $db['vehicleTypes'][$typeIdx]['variants'] : [];
            $id = clean($data['id'] ?? '', 40);
            $subIdx = $id !== '' ? findIndex($variants, static fn($v) => (string)($v['id'] ?? '') === $id) : null;
            $subtype = [
                'id' => $subIdx !== null ? $id : ('vts_' . bin2hex(random_bytes(5))),
                'size' => $size,
                'fuel' => $fuel,
                'label' => trim($size . ($size !== '' && $fuel !== '' ? ' · ' : '') . $fuel),
                'description' => clean($data['description'] ?? '', 200),
                'active' => array_key_exists('active', $data) ? !empty($data['active']) : true,
            ];
            if ($subIdx === null) {
                $variants[] = $subtype;
            } else {
                $variants[$subIdx] = $subtype;
            }
            usort($variants, static fn($a, $b) => strcmp((string)($a['label'] ?? ''), (string)($b['label'] ?? '')));
            $db['vehicleTypes'][$typeIdx]['variants'] = $variants;
            pruneDriverFuelAuthorizations($db);
            pruneLineRestrictions($db);
            $store->write($db);
            respond(['ok' => true, 'subtype' => $subtype, 'db' => $db]);
        }

        case 'deleteVehicleSubtype': {
            $id = clean($input['id'] ?? '', 40);
            $db = $store->load();
            $removed = false;
            foreach ($db['vehicleTypes'] as &$type) {
                if (!is_array($type['variants'] ?? null)) {
                    continue;
                }
                $before = count($type['variants']);
                $type['variants'] = array_values(array_filter(
                    $type['variants'],
                    static fn($v) => (string)($v['id'] ?? '') !== $id
                ));
                if (count($type['variants']) !== $before) {
                    $removed = true;
                }
            }
            unset($type);
            if ($removed) {
                foreach ($db['vehicles'] as &$vehicle) {
                    if ((string)($vehicle['typeId'] ?? '') === $id) {
                        $vehicle['typeId'] = '';
                    }
                }
                unset($vehicle);
            }
            pruneDriverFuelAuthorizations($db);
            pruneLineRestrictions($db);
            $store->write($db);
            respond(['ok' => true, 'db' => $db]);
        }

        case 'saveShift': {
            $data = $input['shift'] ?? null;
            if (!is_array($data) || (int)($data['code'] ?? 0) <= 0) {
                respond(['ok' => false, 'error' => 'Turno no válido.'], 400);
            }
            $db = $store->load();
            $original = (int)($input['originalCode'] ?? 0);
            $code = (int)$data['code'];
            $variants = [];
            foreach (['lv', 'sab', 'dom'] as $kind) {
                $v = $data['variants'][$kind] ?? null;
                if (!is_array($v) || ($v['start'] ?? '') === '' || ($v['end'] ?? '') === '') {
                    continue;
                }
                $start = clean($v['start'], 5);
                $end = clean($v['end'], 5);
                if (!preg_match('/^\d{2}:\d{2}$/', $start) || !preg_match('/^\d{2}:\d{2}$/', $end)) {
                    continue;
                }
                [$sh, $sm] = array_map('intval', explode(':', $start));
                [$eh, $em] = array_map('intval', explode(':', $end));
                $startMin = $sh * 60 + $sm;
                $endMin = $eh * 60 + $em;
                $duration = ($endMin - $startMin + 1440) % 1440;
                if ($duration < 30) {
                    $duration += 1440;
                }
                $variants[$kind] = [
                    'start' => $start,
                    'end' => $end,
                    'startMin' => $startMin,
                    'endMin' => $endMin,
                    'hours' => round($duration / 60, 2),
                    'line' => clean($v['line'] ?? $data['line'] ?? 'REF', 20),
                    'lineLabel' => clean($v['lineLabel'] ?? $v['line'] ?? $data['line'] ?? 'REF', 120),
                    'vehicle' => clean($v['vehicle'] ?? '', 20) ?: null,
                ];
            }
            if (!$variants) {
                respond(['ok' => false, 'error' => 'Añade al menos una variante horaria.'], 400);
            }
            $first = $variants['lv'] ?? reset($variants);
            $shift = [
                'code' => $code,
                'label' => clean($data['label'] ?? ('T' . str_pad((string)$code, 2, '0', STR_PAD_LEFT)), 20),
                'line' => $first['line'],
                'lineLabel' => $first['lineLabel'],
                'vehicle' => $first['vehicle'],
                'variants' => $variants,
            ];
            $idx = $original > 0 ? findIndex($db['shifts'], static fn($s) => (int)$s['code'] === $original) : null;
            $existing = $idx === null ? [] : $db['shifts'][$idx];
            foreach (['active' => true, 'inactiveFrom' => '', 'deepInactive' => false, 'lastSeen' => ''] as $field => $default) {
                $shift[$field] = $existing[$field] ?? $default;
            }
            // Días laborables: si no llegan, se conserva lo guardado. Si llegan
            // vacíos (todos desmarcados), también se conserva para no dejar el
            // turno sin ningún día.
            $shift['lvDays'] = Store::normaliseLvDays(
                array_key_exists('lvDays', $data) ? $data['lvDays'] : null,
                Store::lvDays($existing)
            );
            // Dos casillas en el bloque «Domingos y festivos»: se guarda qué
            // días están activos y se duplica el único horario dom en las
            // variantes dom y/o fest correspondientes. Si se desmarcan ambas,
            // se conservan los días actuales para no dejar el bloque vacío.
            $days = array_values(array_unique(array_intersect(
                (array)($data['domDays'] ?? []), ['dom', 'fest']
            )));
            if (!$days && isset($variants['dom'])) {
                $days = $idx !== null ? Store::domDays($existing) : ['dom', 'fest'];
            }
            $shift['domDays'] = $days;
            // Días de la semana (1 = lunes … 7 = domingo) en que se presta el
            // turno en festivos. Si no llegan, conserva los guardados.
            $shift['festDays'] = Store::normaliseFestDays(
                array_key_exists('festDays', $data) ? $data['festDays'] : null,
                Store::festDays($existing)
            );
            Store::normaliseShiftDomDays($shift);
            if ($idx === null) {
                foreach ($db['shifts'] as $s) {
                    if ((int)$s['code'] === $code) {
                        respond(['ok' => false, 'error' => 'Ya existe un turno con ese código.'], 400);
                    }
                }
                $db['shifts'][] = $shift;
            } else {
                $db['shifts'][$idx] = $shift;
            }
            usort($db['shifts'], static fn($a, $b) => (int)$a['code'] <=> (int)$b['code']);
            $db['needs'] = Store::calculateNeeds($db);
            $store->write($db);
            respond(['ok' => true, 'db' => $db]);
        }

        case 'deleteShift': {
            $code = (int)($input['code'] ?? 0);
            $db = $store->load();
            $db['shifts'] = array_values(array_filter($db['shifts'], static fn($s) => (int)$s['code'] !== $code));
            $db['needs'] = Store::calculateNeeds($db);
            foreach ($db['assignments'] as $month => $rows) {
                foreach ($rows as $k => $v) {
                    if ((string)$v === (string)$code) {
                        unset($rows[$k]);
                    }
                }
                $db['assignments'][$month] = $rows;
            }
            $store->write($db);
            respond(['ok' => true, 'db' => $db]);
        }

        case 'saveHolidays': {
            $rows = $input['holidays'] ?? null;
            if (!is_array($rows)) {
                respond(['ok' => false, 'error' => 'Festivos no válidos.'], 400);
            }
            $out = [];
            foreach ($rows as $h) {
                $date = clean(is_array($h) ? ($h['date'] ?? '') : $h, 10);
                if (!dateOk($date)) {
                    continue;
                }
                $out[$date] = ['date' => $date, 'name' => clean(is_array($h) ? ($h['name'] ?? '') : '', 80) ?: 'Festivo'];
            }
            ksort($out);
            $db = $store->load();
            $db['holidays'] = array_values($out);
            $store->write($db);
            respond(['ok' => true, 'db' => $db]);
        }

        case 'saveNeeds': {
            // Las necesidades ya no se editan: se calculan desde los turnos.
            // Se mantiene la acción por compatibilidad con clientes antiguos.
            $db = $store->load();
            $db['needs'] = Store::calculateNeeds($db);
            $store->write($db);
            respond(['ok' => true, 'db' => $db]);
        }

        // El colaborador solo guarda qué mes está consultando. Es una
        // preferencia de navegación, no una modificación de los ajustes.
        case 'setCurrentMonth': {
            if ((string)($user['role'] ?? '') !== 'colaborador') {
                respond(['ok' => false, 'error' => 'Acción no permitida.'], 403);
            }
            $month = clean($input['month'] ?? '', 7);
            if (!monthOk($month)) {
                respond(['ok' => false, 'error' => 'Mes no válido.'], 400);
            }
            $db = $store->load();
            $db['settings']['currentMonth'] = $month;
            $store->write($db);
            respond(['ok' => true, 'db' => $db]);
        }

        // Los colaboradores pueden fijar los días libres del mes que están
        // preparando. Es el único ajuste que pueden cambiar: reglas, festivos
        // y restauraciones siguen reservados a los administradores.
        case 'saveFreeDays': {
            $month = clean($input['month'] ?? '', 7);
            if (!monthOk($month)) {
                respond(['ok' => false, 'error' => 'Mes no válido.'], 400);
            }
            $value = max(0, min(count(Store::monthDays($month)), (int)($input['freeDays'] ?? 0)));
            $db = $store->load();
            $db['settings']['freeDaysByMonth'][$month] = $value;
            $store->write($db);
            respond(['ok' => true, 'db' => $db]);
        }

        case 'saveSettings': {
            $data = $input['settings'] ?? null;
            if (!is_array($data)) {
                respond(['ok' => false, 'error' => 'Ajustes no válidos.'], 400);
            }
            $db = $store->load();
            $month = clean($data['currentMonth'] ?? '', 7);
            if (monthOk($month)) {
                $db['settings']['currentMonth'] = $month;
            }
            $db['settings']['maxConsecutive'] = max(1, min(14, (int)($data['maxConsecutive'] ?? 5)));
            $db['settings']['exceptionDays'] = max(0, min(14, (int)($data['exceptionDays'] ?? 6)));
            $db['settings']['exceptionRest'] = max(1, min(168, (int)($data['exceptionRest'] ?? 48)));
            $db['settings']['minRest'] = max(0, min(24, (int)($data['minRest'] ?? 12)));
            $db['settings']['reducedRestMin'] = max(1, min(24, (int)($data['reducedRestMin'] ?? 9)));
            $db['settings']['maxReducedRests'] = max(0, min(14, (int)($data['maxReducedRests'] ?? 3)));
            $freeDays = [];
            foreach ((array)($data['freeDaysByMonth'] ?? ($db['settings']['freeDaysByMonth'] ?? [])) as $month => $value) {
                if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string)$month)) {
                    $freeDays[(string)$month] = max(0, min(count(Store::monthDays((string)$month)), (int)$value));
                }
            }
            if ($role !== 'admin') {
                foreach (array_keys($freeDays) as $savedMonth) {
                    if ($store->isArchived((string)$savedMonth)) {
                        unset($freeDays[$savedMonth]);
                    }
                }
            }
            $db['settings']['freeDaysByMonth'] = $freeDays;
            $store->write($db);
            respond(['ok' => true, 'db' => $db]);
        }

        case 'saveGroups': {
            $data = $input['groups'] ?? null;
            if (!is_array($data)) {
                respond(['ok' => false, 'error' => 'Configuración de grupos no válida.'], 400);
            }
            $db = $store->load();
            $groups = Store::normaliseGroupSettings($data, $db);
            $db['settings']['groups'] = $groups;
            Store::useGroupSettings($groups);
            // Si se reducen los grupos, las fichas y líneas de los grupos
            // eliminados quedan sin grupo en lugar de conservar un código inválido.
            Store::normaliseGroupFields($db);
            $store->write($db);
            respond(['ok' => true, 'db' => $db, 'groups' => $groups]);
        }

        case 'saveAbsence': {
            $data = $input['absence'] ?? null;
            if (!is_array($data)) {
                respond(['ok' => false, 'error' => 'Ausencia no válida.'], 400);
            }
            $db = $store->load();
            $driverId = clean($data['driverId'] ?? '', 32);
            $from = clean($data['from'] ?? '', 10);
            $to = clean($data['to'] ?? '', 10);
            $type = Store::normaliseStatusValue(clean($data['type'] ?? 'VA', 2));
            if ($driverId === '' || !dateOk($from) || !dateOk($to) || $to < $from || !in_array($type, Store::ABSENCE_CODES, true)) {
                respond(['ok' => false, 'error' => 'Datos de la ausencia incorrectos.'], 400);
            }
            if ($role !== 'admin' && rangeTouchesArchived($store, $from, $to)) {
                respond(['ok' => false, 'error' => 'El mes está cerrado y archivado; solo el superadministrador puede modificarlo.'], 403);
            }
            $id = clean($data['id'] ?? '', 40) ?: ('abs-' . bin2hex(random_bytes(4)));
            $absence = [
                'id' => $id,
                'driverId' => $driverId,
                'from' => $from,
                'to' => $to,
                'type' => $type,
                'note' => clean($data['note'] ?? '', 120),
            ];
            $idx = findIndex($db['absences'], static fn($a) => (string)$a['id'] === $id);
            if ($idx === null) {
                $db['absences'][] = $absence;
            } else {
                $db['absences'][$idx] = $absence;
            }
            $store->write($db);
            respond(['ok' => true, 'db' => $db]);
        }

        case 'deleteAbsence': {
            $id = clean($input['id'] ?? '', 40);
            $db = $store->load();
            if ($role !== 'admin') {
                foreach ((array)($db['absences'] ?? []) as $absence) {
                    if ((string)($absence['id'] ?? '') === $id
                        && rangeTouchesArchived($store, (string)($absence['from'] ?? ''), (string)($absence['to'] ?? ''))) {
                        respond(['ok' => false, 'error' => 'El mes está cerrado y archivado; solo el superadministrador puede modificarlo.'], 403);
                    }
                }
            }
            $db['absences'] = array_values(array_filter($db['absences'], static fn($a) => (string)$a['id'] !== $id));
            $store->write($db);
            respond(['ok' => true, 'db' => $db]);
        }

        case 'finalizeMonth': {
            // Solo el colaborador que ha preparado el mes cierra su borrador.
            // El servidor vuelve a comprobar que no queden incidencias críticas.
            if ((string)($user['role'] ?? '') !== 'colaborador') {
                respond(['ok' => false, 'error' => 'Acción no permitida.'], 403);
            }
            $month = clean($input['month'] ?? '', 7);
            if (!monthOk($month)) {
                respond(['ok' => false, 'error' => 'Mes no válido.'], 400);
            }
            $db = $store->load();
            if (empty($db['settings']['draftMonths'][$month])) {
                respond(['ok' => false, 'error' => 'Este mes no está pendiente de guardar.'], 400);
            }
            $issues = Store::criticalIssuesFor($db, $month);
            if ($issues) {
                respond(['ok' => false, 'error' => 'Aún quedan incidencias críticas: ' . $issues[0]], 409);
            }
            unset($db['settings']['draftMonths'][$month]);
            $store->write($db);
            respond(['ok' => true, 'db' => $db]);
        }

        case 'autoAssign': {
            $month = clean($input['month'] ?? '', 7);
            if (!monthOk($month)) {
                respond(['ok' => false, 'error' => 'Mes no válido.'], 400);
            }
            $result = $store->autoAssign($month, true, null, (string)($user['role'] ?? ''));
            $db = attachArchivedMonth($store, $result['db'], $month);
            respond(['ok' => true, 'db' => $db, 'stats' => $result['stats']]);
        }

        case 'reset': {
            if (!$auth->verifyPassword((string)$user['id'], (string)($input['password'] ?? ''))) {
                respond(['ok' => false, 'error' => 'La contraseña no es correcta.'], 403);
            }
            $month = clean($input['month'] ?? '', 7);
            $db = $store->reset($month !== '' && monthOk($month) ? $month : null);
            if ($month !== '' && monthOk($month)) {
                $db = attachArchivedMonth($store, $db, $month);
            }
            respond(['ok' => true, 'db' => $db]);
        }

        default:
            respond(['ok' => false, 'error' => 'Acción desconocida: ' . $action], 404);
    }
} catch (RuntimeException $e) {
    respond(['ok' => false, 'error' => $e->getMessage()], 400);
} catch (Throwable $e) {
    respond(['ok' => false, 'error' => $e->getMessage()], 500);
}
