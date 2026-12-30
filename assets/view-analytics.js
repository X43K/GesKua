/* ==========================================================================
   Vistas: resumen del mes y ajustes.
   ========================================================================== */
(() => {
    'use strict';

    const { S, $, $$, h, icon, fmtNum, fmtPct, fmtHours, pad2, STATUS, KIND_LABEL } = G;

    function kpiCard(name, iconName, value, label, sub, tone = '') {
        return `<div class="kpi">
            <div class="kpi-icon ${tone}">${icon(iconName)}</div>
            <div class="kpi-body"><div class="kpi-value" data-kpi="${name}">${value}</div>
            <div class="kpi-label">${label}</div><div class="kpi-sub">${sub}</div></div>
        </div>`;
    }

    /* ======================================================================
       RESUMEN
       ====================================================================== */

    function lineHours(stats) {
        const map = new Map();
        for (const date of stats.days) {
            const kind = G.dayKind(date);
            const cov = stats.coverage.get(date);
            for (const [code, ids] of cov.codes) {
                const v = G.variantFor(code, kind);
                if (!v) continue;
                const line = v.line || 'REF';
                map.set(line, (map.get(line) || 0) + (Number(v.hours) || 0) * ids.length);
            }
        }
        return [...map.entries()].sort((a, b) => b[1] - a[1]);
    }

    function coverageBars(stats) {
        return stats.days.map((date) => {
            const cov = stats.coverage.get(date);
            const pct = Math.min(100, Math.round(cov.ratio * 100));
            const level = cov.missing ? (cov.ratio >= 0.9 ? 'warn' : 'bad') : '';
            return `<div class="bar-col" data-day="${date}" title="${h(`${G.prettyDate(date)} · ${cov.assigned}/${cov.need}`)}">
                <div class="bar ${level}" style="height:${Math.max(4, pct)}%"></div><span>${Number(date.slice(8))}</span>
            </div>`;
        }).join('');
    }

    function alertsList(stats, limit = 8) {
        if (!stats.alerts.length) {
            return `<div class="empty">${icon('check')}<b>Sin incidencias</b><p>Todo cuadra en el mes seleccionado.</p></div>`;
        }
        return stats.alerts.slice(0, limit).map((a, i) => `<div class="alert ${a.sev === 'high' ? 'sev-high' : a.sev === 'low' ? 'sev-low' : ''}" data-alert-index="${i}">
            <div class="alert-icon">${icon(a.sev === 'high' ? 'warning' : a.sev === 'low' ? 'sparkles' : 'clock')}</div>
            <div class="alert-body"><div class="alert-title">${h(a.title)}</div><div class="alert-sub">${h(a.sub || '')}</div></div>
        </div>`).join('');
    }

    function renderResumen() {
        const stats = G.computeMonth();
        const t = stats.totals;
        const lines = lineHours(stats);
        const maxLine = Math.max(1, ...lines.map(([, v]) => v));
        const absences = (S.db.absences || [])
            .filter((a) => a.from.slice(0, 7) <= S.month && a.to.slice(0, 7) >= S.month)
            .sort((a, b) => a.from.localeCompare(b.from));
        const absenceDays = absences.reduce((sum, a) => {
            const from = a.from < S.month + '-01' ? S.month + '-01' : a.from;
            const last = G.monthDays(S.month).slice(-1)[0];
            const to = a.to > last ? last : a.to;
            return sum + G.rangeDays(from, to).length;
        }, 0);

        const ranked = G.rosterDrivers()
            .map((d) => ({ d, st: stats.driverStats.get(String(d.id)) || {} }))
            .sort((a, b) => (b.st.hours || 0) - (a.st.hours || 0))
            .slice(0, 10);

        const rows = ranked.map(({ d, st }, i) => `<tr class="row-click" data-open-driver="${h(d.id)}">
            <td class="num">${i + 1}</td>
            <td><div class="person"><span class="avatar ${i % 2 ? 'alt' : ''}">${h(G.initials(d.name))}</span>
                <div style="min-width:0"><div class="person-name">${h(G.prettyName(d.name))}</div><div class="person-meta">IDC ${h(d.id)}</div></div></div></td>
            <td class="num">${st.work || 0}</td>
            <td class="num">${fmtHours(st.hours || 0)}</td>
            <td class="num">${st.rest || 0}</td>
            <td class="num">${st.maxConsec || 0}</td>
        </tr>`).join('');

        const absRows = absences.map((a) => `<div class="absence-row">
            <span class="tag ${STATUS[a.type]?.tag || ''}">${h(STATUS[a.type]?.short || a.type)} · ${h(STATUS[a.type]?.label || a.type)}</span>
            <div class="absence-main"><b>${h(G.prettyName(G.driverById(a.driverId)?.name || a.driverId))}</b>
                <span>${a.from} → ${a.to}${a.note ? ' · ' + h(a.note) : ''}</span></div>
        </div>`).join('');

        return `
        <div class="page-head">
            <div><h2>Resumen de ${G.monthLabel(S.month)}</h2><p>Cobertura, horas por línea, carga del personal y avisos del cuadrante.</p></div>
            <div class="spacer"></div>
            <button type="button" class="btn btn-sm" data-act="export">${icon('download')} Exportar CSV</button>
            <button type="button" class="btn btn-sm" data-act="print">${icon('print')} Imprimir</button>
        </div>
        <div class="kpi-row">
            ${kpiCard('r-cov', 'grid', fmtPct(t.coverage * 100), 'Cobertura', `${fmtNum(t.assigned)} de ${fmtNum(t.need)} servicios`, t.coverage >= .995 ? '' : 'warn')}
            ${kpiCard('r-days', 'check', `${t.fullDays}/${stats.days.length}`, 'Días completos', 'Con la plantilla necesaria')}
            ${kpiCard('r-hours', 'clock', fmtNum(t.hours) + ' h', 'Horas planificadas', `${fmtHours(t.assigned ? t.hours / t.assigned : 0)} por turno`)}
            ${kpiCard('r-abs', 'calendar', fmtNum(absenceDays), 'Días de ausencia', `${absences.length} registros · ${G.absenceTotal(t.status)} días · ${t.status.PI + t.status.PC + t.status.PF} P · ${t.status.HS} HS · ${t.status.HR} R`)}
            ${kpiCard('r-alert', 'warning', fmtNum(t.high + t.medium), 'Incidencias', `${t.high} críticas · ${t.medium} avisos`, t.high ? 'bad' : t.medium ? 'warn' : '')}
        </div>
        <div class="two-col">
            <section class="panel">
                <div class="panel-head"><div><h3>Cobertura diaria</h3><p>Servicios asignados frente a los necesarios</p></div></div>
                <div class="chart"><div class="chart-bars">${coverageBars(stats)}</div></div>
            </section>
            <section class="panel">
                <div class="panel-head"><div><h3>Horas por línea</h3><p>Reparto de la carga del mes</p></div></div>
                <div class="hbars">${lines.slice(0, 10).map(([line, hours]) => `<div class="hbar">
                    <span class="hbar-label" title="${h(G.lineFor(line)?.name || line)}">${h(line)}</span>
                    <div class="hbar-track"><i style="width:${Math.round((hours / maxLine) * 100)}%;background:${G.lineColor(line)}"></i></div>
                    <span class="hbar-value">${fmtNum(hours)} h</span>
                </div>`).join('') || `<div class="empty">Sin servicios este mes</div>`}</div>
            </section>
        </div>
        <div class="two-col">
            <section class="panel">
                <div class="panel-head"><div><h3>Mayor carga</h3><p>Conductores con más horas planificadas</p></div>
                    <div class="panel-actions"><button type="button" class="btn btn-sm" data-goto="personal">Ver personal</button></div></div>
                <div class="table-wrap"><table class="data">
                    <thead><tr><th class="num">#</th><th>Conductor</th><th class="num">Turnos</th><th class="num">Horas</th><th class="num">Libres</th><th class="num">Seguidos</th></tr></thead>
                    <tbody>${rows || `<tr><td colspan="6"><div class="empty">Sin datos</div></td></tr>`}</tbody>
                </table></div>
            </section>
            <section class="panel">
                <div class="panel-head"><div><h3>Incidencias</h3><p>${t.high} críticas · ${t.medium} avisos · ${t.low} informativas</p></div>
                    ${stats.alerts.length ? '<div class="panel-actions"><button type="button" class="btn btn-sm" data-act="all-alerts">Ver todas</button></div>' : ''}</div>
                <div class="alerts" id="resumen-alerts">${alertsList(stats)}</div>
            </section>
        </div>
        <section class="panel" style="margin-top:12px">
            <div class="panel-head"><div><h3>Ausencias del mes</h3><p>Vacaciones, bajas y asuntos propios registrados</p></div>
                <div class="panel-actions"><button type="button" class="btn btn-sm" data-goto="personal">Gestionar</button></div></div>
            <div class="absence-list">${absRows || `<div class="empty">${icon('calendar')}<b>Sin ausencias</b><p>No hay ausencias registradas en este mes.</p></div>`}</div>
        </section>`;
    }

    function bindResumen() {
        const view = $('#view');
        view.onclick = (e) => {
            const act = e.target.closest('[data-act]');
            if (act) {
                if (act.dataset.act === 'export') G.exportCsv();
                else if (act.dataset.act === 'print') window.print();
                else if (act.dataset.act === 'all-alerts') openAlertsModal();
                return;
            }
            const go = e.target.closest('[data-goto]');
            if (go) { G.setView(go.dataset.goto); return; }
            const alert = e.target.closest('[data-alert-index]');
            if (alert) {
                const item = G.S.lastAlerts[Number(alert.dataset.alertIndex)];
                if (!item) return;
                if (item.driverId && item.date) G.openCellInspector(item.driverId, item.date);
                else if (item.date) G.openDayDrawer(item.date);
                return;
            }
            const row = e.target.closest('[data-open-driver]');
            if (row) G.setView('personal');
        };
    }

    function openAlertsModal() {
        const stats = G.computeMonth();
        const list = stats.alerts.map((a, i) => `<div class="alert ${a.sev === 'high' ? 'sev-high' : a.sev === 'low' ? 'sev-low' : ''}" data-alert-index="${i}">
            <div class="alert-icon">${icon(a.sev === 'high' ? 'warning' : a.sev === 'low' ? 'sparkles' : 'clock')}</div>
            <div class="alert-body"><div class="alert-title">${h(a.title)}</div><div class="alert-sub">${h(a.sub || '')}</div></div>
        </div>`).join('');
        G.openModal({
            title: 'Todas las incidencias',
            subtitle: `${G.monthLabel(S.month)} · ${stats.alerts.length} incidencias`,
            wide: true,
            body: `<div class="alerts" style="max-height:60vh;padding:0">${list || '<div class="empty">Sin incidencias</div>'}</div>`,
            footer: `<span class="spacer"></span><button type="button" class="btn" data-close>Cerrar</button>`,
            onMount: (card, close) => {
                card.querySelector('.modal-body').addEventListener('click', (e) => {
                    const item = e.target.closest('[data-alert-index]');
                    if (!item) return;
                    const alert = stats.alerts[Number(item.dataset.alertIndex)];
                    close();
                    if (alert.driverId && alert.date) G.openCellInspector(alert.driverId, alert.date);
                    else if (alert.date) G.openDayDrawer(alert.date);
                });
            },
        });
    }

    /* ======================================================================
       AJUSTES
       ====================================================================== */

    /* ======================================================================
       GRUPOS
       ====================================================================== */

    const GROUP_LIMIT = 12;

    function groupUsage(code) {
        let people = 0;
        let lines = 0;
        for (const driver of S.db?.drivers || []) {
            if (G.normaliseGroup(driver.primaryGroup) === code
                || G.normaliseGroups(driver.secondaryGroups).includes(code)) people++;
        }
        for (const line of S.db?.lines || []) {
            if (G.normaliseGroup(line.primaryGroup) === code
                || G.normaliseGroups(line.secondaryGroups).includes(code)) lines++;
        }
        return `${people} ficha${people === 1 ? '' : 's'} · ${lines} línea${lines === 1 ? '' : 's'}`;
    }

    /* Conductores y turnos disponibles de cada grupo. El máximo diario de
       turnos es el número de puestos fijos que puede tener una línea fija;
       los conductores que sobran son los residuales en correturnos. */
    function groupAssignStats(config = G.groupConfig()) {
        const multi = config.mode === 'multi';
        const groupForLine = (line) => {
            const code = G.normaliseGroup(line?.primaryGroup, config);
            return code || (multi ? '' : '1');
        };
        const stats = new Map(config.codes.map((code) => [code, {
            drivers: 0, available: 0, fixed: 0, residual: 0,
        }]));
        for (const driver of G.rosterDrivers()) {
            const code = G.normaliseGroup(driver.primaryGroup, config) || (multi ? '' : '1');
            if (stats.has(code)) stats.get(code).drivers++;
        }
        const shifts = (S.db?.shifts || []).filter((shift) => shift && !shift.deepInactive && shift.active !== false);
        for (const date of G.monthDays(S.month)) {
            const kind = G.dayKind(date);
            const counts = new Map();
            for (const shift of shifts) {
                if (!shift.variants || !shift.variants[kind] || !G.shiftRunsOn(shift, date, kind)) continue;
                const line = G.lineFor(G.shiftLineFor(shift, kind)) || G.lineFor(shift.line);
                const code = groupForLine(line);
                if (!stats.has(code)) continue;
                counts.set(code, (counts.get(code) || 0) + 1);
            }
            for (const [code, count] of counts) {
                const entry = stats.get(code);
                if (count > entry.available) entry.available = count;
            }
        }
        for (const entry of stats.values()) {
            entry.fixed = Math.min(entry.drivers, entry.available);
            entry.residual = Math.max(0, entry.drivers - entry.available);
        }
        return stats;
    }

    function groupModeHint(code, mode, stats) {
        if (mode !== 'fixed') {
            return 'Correturnos: todos los conductores rotan por turnos.';
        }
        const entry = stats.get(code) || { drivers: 0, available: 0, fixed: 0, residual: 0 };
        return `Línea fija: ${entry.fixed} fijos · ${entry.residual} residuales en correturnos (${entry.drivers} conductores para ${entry.available} turnos disponibles).`;
    }

    function groupNameFields(names, colors, assignModes, editable) {
        const config = G.groupConfig();
        const stats = groupAssignStats(config);
        return names.map((name, index) => {
            const mode = assignModes[index] === 'fixed' ? 'fixed' : 'correturnos';
            return `<div class="field">
                <label>Grupo ${index + 1}</label>
                <div style="display:flex;gap:8px;align-items:center">
                    <input type="color" data-group-color="${index}" value="${h(colors[index] || G.groupPalette[index % G.groupPalette.length])}" ${editable ? '' : 'disabled'} title="Color del grupo ${index + 1}" style="width:48px;height:38px;padding:2px;flex:0 0 auto">
                    <input data-group-name="${index}" maxlength="40" value="${h(name)}" ${editable ? '' : 'readonly'} aria-label="Nombre del grupo ${index + 1}">
                </div>
                <label style="margin-top:8px">Autoasignación</label>
                <select data-group-assign-mode="${index}" ${editable ? '' : 'disabled'} aria-label="Modo de autoasignación del grupo ${index + 1}">
                    <option value="correturnos" ${mode === 'correturnos' ? 'selected' : ''}>Correturnos</option>
                    <option value="fixed" ${mode === 'fixed' ? 'selected' : ''}>Línea fija</option>
                </select>
                <span class="field-hint" data-group-mode-hint="${index}">${h(groupUsage(String(index + 1)))} · ${h(groupModeHint(String(index + 1), mode, stats))}</span>
            </div>`;
        }).join('');
    }

    function readGroupNames() {
        return $$('[data-group-name]', $('#view')).map((input) => input.value.trim());
    }

    function readGroupColors() {
        return $$('[data-group-color]', $('#view')).map((input) => input.value);
    }

    function readGroupModes() {
        return $$('[data-group-assign-mode]', $('#view')).map((select) => select.value === 'fixed' ? 'fixed' : 'correturnos');
    }

    function paintGroupNames(names, colors, assignModes, editable) {
        const box = $('#set-group-names');
        if (box) box.innerHTML = groupNameFields(names, colors, assignModes, editable);
    }

    function groupColorAt(colors, index) {
        return colors[index] || G.groupPalette[index % G.groupPalette.length];
    }

    function askGroupCount(current = 2) {
        return new Promise((resolve) => {
            let done = false;
            const finish = (value) => { if (!done) { done = true; resolve(value); } };
            G.openModal({
                title: 'Número de grupos',
                subtitle: 'Vas a activar el modo multigrupo',
                body: `<div class="field">
                    <label for="ask-group-count">¿Cuántos grupos quieres configurar?</label>
                    <input type="number" id="ask-group-count" min="2" max="${GROUP_LIMIT}" step="1" value="${Math.max(2, Math.min(GROUP_LIMIT, current))}">
                    <span class="field-hint">Podrás ponerles nombre propio después. Se admiten entre 2 y ${GROUP_LIMIT} grupos.</span>
                </div>`,
                footer: `<span class="spacer"></span>
                    <button type="button" class="btn" data-cancel>Cancelar</button>
                    <button type="button" class="btn btn-primary" data-accept>Continuar</button>`,
                onClose: () => finish(null),
                onMount: (card, close) => {
                    const input = card.querySelector('#ask-group-count');
                    card.querySelector('[data-cancel]').addEventListener('click', () => { finish(null); close(); });
                    card.querySelector('[data-accept]').addEventListener('click', () => {
                        const value = Math.trunc(Number(input.value));
                        if (!Number.isFinite(value) || value < 2 || value > GROUP_LIMIT) {
                            G.toast(`Indica un número entre 2 y ${GROUP_LIMIT}.`, 'bad');
                            input.focus();
                            return;
                        }
                        finish(value);
                        close();
                    });
                },
            });
        });
    }

    function renderAjustes() {
        const settings = S.db.settings || {};
        const general = Number(settings.maxConsecutive) || 5;
        const extra = settings.exceptionDays === undefined ? 6 : Number(settings.exceptionDays);
        const excHours = settings.exceptionRest === undefined ? 48 : Number(settings.exceptionRest);
        const minHours = settings.minRest === undefined ? 12 : Number(settings.minRest);
        const reducedHours = settings.reducedRestMin === undefined ? 9 : Number(settings.reducedRestMin);
        const maxReduced = settings.maxReducedRests === undefined ? 3 : Number(settings.maxReducedRests);
        const exceptionOn = Number.isFinite(extra) && extra > general;
        const holidays = (S.db.holidays || []).map((x) => (typeof x === 'string' ? { date: x, name: 'Festivo' } : x))
            .sort((a, b) => a.date.localeCompare(b.date));
        const monthAssignments = Object.keys(S.db.assignments?.[S.month] || {}).length;
        const holidaysMonth = holidays.filter((h) => h.date.slice(0, 7) === S.month);
        const groups = G.groupConfig();
        const canGroups = G.canManageGroups !== false;

        // Las necesidades llegan calculadas desde el servidor a partir de los turnos.
        // En laborables un turno puede prestarse solo algunos días, así que se
        // suma la necesidad real de cada fecha y no días × necesidad global.
        const monthDates = G.monthDays(S.month);
        const dayCounts = { lv: 0, sab: 0, dom: 0, fest: 0 };
        const dailyNeeds = monthDates.map((date) => {
            const kind = G.dayKind(date);
            dayCounts[kind]++;
            return { date, kind, need: G.needFor(kind, date) };
        });
        const needSums = { lv: 0, sab: 0, dom: 0, fest: 0 };
        const needMax = { lv: 0, sab: 0, dom: 0, fest: 0 };
        dailyNeeds.forEach((d) => {
            needSums[d.kind] += d.need;
            needMax[d.kind] = Math.max(needMax[d.kind], d.need);
        });
        const needTypes = [
            ['lv', 'Laborables'],
            ['sab', 'Sábados'],
            ['dom', 'Domingos'],
            ['fest', 'Festivos'],
        ];
        const needRows = needTypes.map(([k, label]) => {
            const count = dayCounts[k] || 0;
            const values = dailyNeeds.filter((d) => d.kind === k).map((d) => d.need);
            const min = values.length ? Math.min(...values) : 0;
            const max = values.length ? Math.max(...values) : 0;
            const daily = k === 'lv' && min !== max ? `${min}–${max}` : String(max);
            return `<tr><td>${label}</td><td class="num">${count}</td><td class="num"><b>${daily}</b></td><td class="num">${fmtNum(needSums[k] || 0)}</td></tr>`;
        }).join('');
        const needTotal = dailyNeeds.reduce((sum, d) => sum + d.need, 0);
        const plan = G.turnPlan(S.month, needTotal);
        const freeDays = G.freeDaysFor(S.month);

        // Desglose por grupo: cada turno se asigna al grupo de la línea que
        // presta ese tipo de día. Se usa la misma fórmula que el plan general.
        const groupNeedBlock = (() => {
            const multi = groups.mode === 'multi';
            const counts = new Map(groups.codes.map((code) => [code, { lv: 0, sab: 0, dom: 0, fest: 0 }]));
            const ungrouped = { lv: 0, sab: 0, dom: 0, fest: 0 };
            for (const shift of S.db.shifts || []) {
                if (!shift || shift.deepInactive) continue;
                for (const kind of G.DAY_KINDS) {
                    if (!shift.variants || !shift.variants[kind]) continue;
                    const line = G.lineFor(G.shiftLineFor(shift, kind)) || G.lineFor(shift.line);
                    const code = G.normaliseGroup(line?.primaryGroup)
                        || G.normaliseGroups(line?.secondaryGroups)[0]
                        || (multi ? '' : groups.codes[0]);
                    const bucket = counts.get(code);
                    if (bucket) bucket[kind]++;
                    else ungrouped[kind]++;
                }
            }
            const monthServices = (values) => dayCounts.lv * values.lv
                + dayCounts.sab * values.sab
                + dayCounts.dom * values.dom
                + dayCounts.fest * values.fest;
            const stats = groupAssignStats(groups);
            const row = (name, color, values, code, index) => {
                const groupPlan = G.turnPlan(S.month, monthServices(values));
                const dot = color
                    ? `<span class="group-dot" style="background:${h(color)}"></span>`
                    : '<span class="group-dot is-none"></span>';
                const entry = code ? stats.get(code) : null;
                const mode = index != null ? groups.assignModes[index] : 'correturnos';
                const residual = entry && mode === 'fixed'
                    ? `<b>${fmtNum(entry.residual)}</b><span class="field-hint" style="display:block">${fmtNum(entry.drivers)} − ${fmtNum(entry.available)}</span>`
                    : '—';
                return `<tr><td>${dot}${h(name)}</td><td class="num">${groupPlan.workDays}</td><td class="num"><b>${fmtNum(groupPlan.shifts)}</b></td><td class="num">${fmtNum(groupPlan.drivers)}</td><td class="num">${fmtNum(groupPlan.capacity)}</td><td class="num">${fmtNum(groupPlan.x)}</td><td class="num">${residual}</td></tr>`;
            };
            const rows = groups.names.map((name, index) => row(
                name,
                groups.colors[index] || '',
                counts.get(groups.codes[index]) || { lv: 0, sab: 0, dom: 0, fest: 0 },
                groups.codes[index],
                index
            ));
            if (monthServices(ungrouped) > 0) {
                rows.push(row('Sin grupo', '', ungrouped, '', null));
            }
            return `<div class="rule-note" style="margin-top:12px">
                <b>${multi ? 'Necesidad por grupo' : 'Necesidad del grupo'} en ${G.monthLabel(S.month)}</b>
                <p>Misma fórmula que el plan general: ${plan.days} días − ${plan.free} libres = ${plan.workDays} días de trabajo. Los turnos se asignan al grupo de la línea que los presta.</p>
                <p>En <b>línea fija</b>, los residuales son los conductores del grupo que no caben en los turnos disponibles: <code>conductores − turnos disponibles</code>. Los turnos disponibles son el máximo de turnos que coinciden en un mismo día. Esos residuales trabajan en correturnos.</p>
                <div class="table-wrap" style="margin-top:8px">
                    <table class="data">
                        <thead><tr><th>Grupo</th><th class="num">Días de trabajo</th><th class="num">Turnos/mes</th><th class="num">Conductores</th><th class="num">Capacidad</th><th class="num">Jornadas X</th><th class="num">Residuales</th></tr></thead>
                        <tbody>${rows.join('')}</tbody>
                    </table>
                </div>
            </div>`;
        })();

        const holidayRows = holidaysMonth.map((hol) => `<div class="holiday-row">
            <b>${h(hol.date)}</b><span>${h(hol.name || 'Festivo')}</span>
            ${G.canEditSettings === false ? '' : `<button type="button" class="icon-btn" data-del-holiday="${h(hol.date)}" title="Eliminar">${icon('trash')}</button>`}
        </div>`).join('');

        return `
        <div class="page-head">
            <div><h2>Ajustes de la aplicación</h2><p>Necesidades del servicio, reglas del cuadrante, festivos y datos guardados.</p></div>
        </div>
        <div class="two-col">
            <section class="panel">
                <div class="panel-head"><div><h3>Necesidades diarias</h3><p>Calculadas desde los turnos que existen</p></div>
                    <div class="panel-actions"><span class="tag info">${G.canEdit === false ? 'Solo lectura' : 'Días libres editables'}</span></div></div>
                <div class="modal-body">
                    <div class="form-grid">
                        <div class="field"><label>Laborables</label><input type="number" id="need-lv" value="${needMax.lv}" readonly></div>
                        <div class="field"><label>Sábados</label><input type="number" id="need-sab" value="${needMax.sab}" readonly></div>
                        <div class="field"><label>Domingos</label><input type="number" id="need-dom" value="${needMax.dom}" readonly></div>
                        <div class="field"><label>Festivos</label><input type="number" id="need-fest" value="${needMax.fest}" readonly></div>
                        <div class="field"><label>Días libres en ${G.monthLabel(S.month)}</label><input type="number" id="set-free-days" min="0" max="${plan.days}" value="${freeDays}" ${G.canEdit === false ? 'readonly' : ''}></div>
                    </div>
                    <p class="field-hint" style="margin-top:8px">Se actualizan solas al crear, editar o eliminar turnos. Un turno cuenta para un tipo de día si tiene horario de ese tipo. En laborables y en festivos solo cuentan los días de la semana marcados en cada turno; en el bloque de domingos se elige de forma independiente si se presta en domingos, festivos o ambos. Los días libres se fijan por mes: por defecto ${G.defaultFreeDays(S.month)} en ${G.monthLabel(S.month)} <code>(( ${plan.days} × 8 h ) − 166 h) / 8 h</code>, redondeado al más cercano.</p>
                    ${G.isColaborador && G.canEdit !== false ? '<div style="margin-top:10px"><button type="button" class="btn btn-sm" data-save-free-days>Guardar días libres</button></div>' : ''}
                    <div class="rule-note" style="margin-top:10px">
                        <b>Plan de ${G.monthLabel(S.month)}</b>
                        <p>${plan.days} días − ${plan.free} libres = <b>${plan.workDays} días de trabajo</b>. Con ${fmtNum(plan.shifts)} turnos por cubrir hacen falta <b>${fmtNum(plan.drivers)} conductores</b> (<code>ceil(${fmtNum(plan.shifts)} / ${plan.workDays || 1})</code>). La capacidad es ${fmtNum(plan.capacity)} jornadas, por lo que quedan <b>${fmtNum(plan.x)} jornadas X</b> (${plan.x ? 'se marcan como jornada sin turno' : 'sin jornadas virtuales'}).</p>
                    </div>
                    <table class="data" style="margin-top:10px">
                        <thead><tr><th>Tipo de día</th><th class="num">Días en ${G.monthLabel(S.month)}</th><th class="num">Turnos/día</th><th class="num">Servicios del mes</th></tr></thead>
                        <tbody>${needRows}</tbody>
                        <tfoot><tr><td colspan="3"><b>Total del mes</b></td><td class="num"><b>${fmtNum(needTotal)}</b></td></tr></tfoot>
                    </table>
                    ${groupNeedBlock}
                </div>
            </section>
            <section class="panel">
                <div class="panel-head"><div><h3>Reglas del cuadrante</h3><p>Límites que aplican la autoasignación y la asignación manual</p></div>
                    ${G.canEditSettings === false ? '<div class="panel-actions"><span class="tag info">Solo lectura</span></div>' : ''}</div>
                <div class="modal-body">
                    <div class="form-grid">
                        <div class="field"><label>Máximo de días seguidos</label><input type="number" id="set-max" min="1" max="14" value="${general}" ${G.canEditSettings === false ? 'readonly' : ''}></div>
                        <div class="field"><label>Días seguidos con excepción (0 = sin excepción)</label><input type="number" id="set-exc-days" min="0" max="14" value="${Number.isFinite(extra) ? extra : 6}" ${G.canEditSettings === false ? 'readonly' : ''}></div>
                        <div class="field"><label>Descanso continuo para la excepción (h)</label><input type="number" id="set-exc-hours" min="1" max="168" value="${Number.isFinite(excHours) ? excHours : 48}" ${G.canEditSettings === false ? 'readonly' : ''}></div>
                        <div class="field"><label>Descanso mínimo entre turnos (h)</label><input type="number" id="set-rest" min="0" max="24" value="${Number.isFinite(minHours) ? minHours : 12}" ${G.canEditSettings === false ? 'readonly' : ''}></div>
                        <div class="field"><label>Descanso diario reducido mínimo (h)</label><input type="number" id="set-reduced-rest" min="1" max="24" value="${Number.isFinite(reducedHours) ? reducedHours : 9}" ${G.canEditSettings === false ? 'readonly' : ''}></div>
                        <div class="field"><label>Máximo de descansos reducidos (0 = sin excepción)</label><input type="number" id="set-max-reduced" min="0" max="14" value="${Number.isFinite(maxReduced) ? maxReduced : 3}" ${G.canEditSettings === false ? 'readonly' : ''}></div>
                    </div>
                    <p class="field-hint" style="margin-top:8px">Los cambios afectan a los avisos del mes, a la asignación manual y a la próxima autoasignación. Al generar un mes se tienen en cuenta los últimos días del anterior para las rachas y el descanso entre turnos. Si cambia la ley, ajuste aquí ambos límites y el descanso exigido.</p>
                    <div class="rule-note rule-note-general" style="margin-top:12px">
                        <b>Regla general: hasta ${general} días consecutivos</b>
                        <p>El límite normal es de ${general} días de trabajo seguidos. Lo aplican la autoasignación y la asignación manual, y produce los avisos del cuadrante.</p>
                    </div>
                    <div class="rule-note rule-note-exception" style="margin-top:8px">
                        <b>${exceptionOn ? `Excepción: ${extra} días consecutivos solo con ${excHours} h de descanso propio` : 'Excepción desactivada'}</b>
                        <p>${exceptionOn
                            ? `Se pueden forzar ${extra} días seguidos únicamente si ese bloque tiene, antes o después, ${excHours} h de descanso continuo que no se reutilizan para otro bloque. El mismo descanso no vale para dos bloques: hace falta un descanso propio distinto para cada uno. La autoasignación y la asignación manual aplican esta excepción automáticamente.`
                            : 'La excepción está desactivada: para volver a activarla, indique un número de días mayor que el máximo general.'}</p>
                        ${exceptionOn ? `<p>Las ${excHours} h pueden repartirse en medias jornadas: por ejemplo, si se trabaja el viernes, al descansar desde el final de esa jornada, todo el sábado y hasta el inicio de la jornada del domingo se suman ${excHours} h y se puede volver al trabajo el domingo.</p>` : ''}
                    </div>
                    <div class="rule-note rule-note-exception" style="margin-top:8px">
                        <b>${maxReduced > 0 ? `Descansos reducidos: hasta ${maxReduced} entre descansos semanales` : 'Descansos reducidos desactivados'}</b>
                        <p>El descanso diario normal es de ${minHours} h. Se admiten descansos de ${reducedHours} h a menos de ${minHours} h, hasta ${maxReduced} veces entre el final de un descanso semanal de ${excHours} h y el inicio del siguiente. No se mide por semana natural: pueden ser días seguidos o alternos y el descanso semanal reinicia el contador. Las horas que faltan hasta ${minHours} h no se recuperan más adelante.</p>
                        ${maxReduced > 0
                            ? `<p>También consumen cupo los descansos de 11 a menos de ${minHours} h: cualquier descanso por debajo del mínimo normal cuenta. Por debajo de ${reducedHours} h el descanso se rechaza.</p>`
                            : '<p>Con 0 no se permite ningún descanso por debajo del mínimo normal de ' + minHours + ' h.</p>'}
                    </div>
                    ${G.canEditSettings === false ? '' : '<div style="margin-top:12px"><button type="button" class="btn btn-primary btn-sm" data-save-settings>Guardar reglas</button></div>'}
                </div>
            </section>
        </div>
        <section class="panel" style="margin-top:12px">
            <div class="panel-head"><div><h3>Grupos del personal y las líneas</h3><p>Un grupo único o varios grupos con nombre propio.</p></div>
                <div class="panel-actions"><span class="tag info">${groups.names.length === 1 ? 'Único grupo' : 'Multigrupo'}</span></div></div>
            <div class="modal-body">
                <div class="form-grid">
                    <div class="field"><label>Configuración</label>
                        <select id="set-group-mode" ${canGroups ? '' : 'disabled'}>
                            <option value="single" ${groups.mode === 'single' ? 'selected' : ''}>Único grupo</option>
                            <option value="multi" ${groups.mode === 'multi' ? 'selected' : ''}>Multigrupo</option>
                        </select>
                        <span class="field-hint">El modo multigrupo pregunta cuántos grupos quieres y permite ponerles nombre.</span>
                    </div>
                    <div class="field" id="group-count-field" style="${groups.mode === 'multi' ? '' : 'display:none'}">
                        <label>¿Cuántos grupos?</label>
                        <input type="number" id="set-group-count" min="2" max="${GROUP_LIMIT}" step="1" value="${Math.max(2, groups.names.length)}" ${canGroups ? '' : 'readonly'}>
                        <span class="field-hint">Entre 2 y ${GROUP_LIMIT} grupos.</span>
                    </div>
                </div>
                <div class="form-grid" id="set-group-names" style="margin-top:8px">${groupNameFields(groups.names, groups.colors, groups.assignModes, canGroups)}</div>
                <p class="field-hint" style="margin-top:8px">Estos nombres aparecen al editar fichas de personal y líneas. Si reduces el número de grupos, las fichas y líneas que tuvieran un grupo eliminado quedarán sin grupo.</p>
                ${canGroups ? '<div style="margin-top:12px"><button type="button" class="btn btn-primary btn-sm" data-save-groups>Guardar grupos</button></div>' : ''}
            </div>
        </section>
        <section class="panel" style="margin-top:12px">
            <div class="panel-head"><div><h3>Festivos de ${G.monthLabel(S.month)}</h3><p>Usan el horario del bloque de domingos solo en los turnos con la casilla «Festivo» activada.</p></div>
                <div class="panel-actions"><span class="tag info">${holidaysMonth.length} este mes</span></div></div>
            <div class="modal-body">
                <div class="toolbar" style="margin-bottom:10px">
                    ${G.canEditSettings === false ? '' : `<input type="date" class="input" id="holiday-date" value="${S.month}-01">
                    <input type="text" class="input" id="holiday-name" placeholder="Nombre del festivo" style="width:220px">
                    <button type="button" class="btn btn-sm" data-add-holiday>${icon('plus')} Añadir festivo</button>`}
                    <span class="spacer"></span>
                    <button type="button" class="btn btn-sm btn-ghost" data-holidays-year>Ver todos los festivos (${holidays.length})</button>
                </div>
                <div class="holiday-list">${holidayRows || `<div class="empty">${icon('calendar')}<b>Sin festivos este mes</b><p>${G.canEditSettings === false ? 'Los festivos los gestiona un administrador; aquí solo se consultan.' : 'Añade los festivos locales o autonómicos para ajustar la necesidad.'}</p></div>`}</div>
            </div>
        </section>
        <div class="two-col">
            <section class="panel">
                <div class="panel-head"><div><h3>Datos guardados</h3><p>Resumen del estado actual</p></div></div>
                <div class="modal-body">
                    <div class="drawer-stat">
                        <div><b>${fmtNum(G.rosterDrivers().length)}</b><span>conductores</span></div>
                        <div><b>${fmtNum(G.visibleVehicles().length)}</b><span>vehículos</span></div>
                        <div><b>${fmtNum(G.visibleShifts().length)}</b><span>turnos</span></div>
                        <div><b>${fmtNum(monthAssignments)}</b><span>asignaciones</span></div>
                        <div><b>${fmtNum((S.db.absences || []).length)}</b><span>ausencias</span></div>
                        <div><b>${fmtNum(holidays.length)}</b><span>festivos</span></div>
                    </div>
                    <p class="field-hint">Persistencia en <code>data/db.json</code>. La plantilla inicial vacía está en <code>data/seed.json</code>.</p>
                    <div class="toolbar" style="margin-top:12px">
                        <button type="button" class="btn btn-sm" data-act="export">${icon('download')} Exportar CSV</button>
                        <button type="button" class="btn btn-sm" data-act="print">${icon('print')} Imprimir</button>
                    </div>
                </div>
            </section>
            ${G.isAdmin !== true && G.isEditor !== true ? '' : `<section class="panel">
                <div class="panel-head"><div><h3>Restablecer</h3><p>Operaciones destructivas sobre los datos</p></div></div>
                <div class="modal-body">
                    <p class="field-hint" style="margin-bottom:10px">La limpieza del mes conserva la plantilla, la flota, los turnos, los festivos y las ausencias.${G.isAdmin === true ? ' La restauración completa vuelve a la plantilla vacía.' : ''}</p>
                    <div class="toolbar">
                        <button type="button" class="btn btn-danger btn-sm" data-reset-month>${icon('trash')} Limpiar ${G.monthLabel(S.month)}</button>
                        ${G.isAdmin === true ? `<button type="button" class="btn btn-danger btn-sm" data-reset-all>${icon('undo')} Restaurar plantilla vacía</button>` : ''}
                    </div>
                </div>
            </section>`}
        </div>`;
    }

    function bindAjustes() {
        const view = $('#view');
        view.onclick = async (e) => {
            const act = e.target.closest('[data-act]');
            if (act) {
                if (act.dataset.act === 'export') G.exportCsv();
                else if (act.dataset.act === 'print') window.print();
                return;
            }

            if (e.target.closest('[data-save-free-days]')) {
                const raw = Number($('#set-free-days').value);
                const value = Math.max(0, Math.min(
                    G.monthDays(S.month).length,
                    Number.isFinite(raw) ? Math.trunc(raw) : G.defaultFreeDays(S.month)
                ));
                try {
                    const res = await G.api('saveFreeDays', { month: S.month, freeDays: value });
                    S.db.settings = res.db.settings;
                    S.cache = null;
                    S.rev++;
                    G.render();
                    G.toast('Días libres actualizados');
                } catch (err) { G.toast('No se pudo guardar: ' + err.message, 'bad'); }
                return;
            }

            if (e.target.closest('[data-save-groups]')) {
                if (G.canManageGroups === false) {
                    G.toast('Tu cuenta es de solo lectura.', 'bad');
                    return;
                }
                const mode = $('#set-group-mode').value === 'multi' ? 'multi' : 'single';
                const countInput = $('#set-group-count');
                const count = mode === 'single'
                    ? 1
                    : Math.max(2, Math.min(GROUP_LIMIT, Math.trunc(Number(countInput?.value)) || 2));
                const current = readGroupNames();
                const currentColors = readGroupColors();
                const currentModes = readGroupModes();
                const names = Array.from({ length: count }, (_, index) => current[index] || `Grupo ${index + 1}`);
                const colors = Array.from({ length: count }, (_, index) => groupColorAt(currentColors, index));
                const assignModes = Array.from({ length: count }, (_, index) => currentModes[index] === 'fixed' ? 'fixed' : 'correturnos');
                const seen = new Set();
                for (const name of names) {
                    const key = name.toLocaleLowerCase('es');
                    if (seen.has(key)) {
                        G.toast('Los nombres de los grupos deben ser distintos.', 'bad');
                        return;
                    }
                    seen.add(key);
                }
                try {
                    const res = await G.api('saveGroups', { groups: { mode, names, colors, assignModes } });
                    S.db = res.db;
                    G.buildIndexes();
                    S.cache = null;
                    S.rev++;
                    G.render();
                    G.toast('Grupos actualizados');
                } catch (err) { G.toast('No se pudo guardar: ' + err.message, 'bad'); }
                return;
            }

            if (e.target.closest('[data-save-settings]')) {
                const readInt = (sel, fallback) => {
                    const n = Number($(sel).value);
                    return Number.isFinite(n) ? Math.trunc(n) : fallback;
                };
                const freeDaysByMonth = { ...(S.db.settings?.freeDaysByMonth || {}) };
                const maxFree = G.monthDays(S.month).length;
                freeDaysByMonth[S.month] = Math.max(0, Math.min(maxFree, readInt('#set-free-days', G.defaultFreeDays(S.month))));
                const settings = {
                    ...S.db.settings,
                    currentMonth: S.month,
                    freeDaysByMonth,
                    maxConsecutive: Math.max(1, Math.min(14, readInt('#set-max', 5))),
                    exceptionDays: Math.max(0, Math.min(14, readInt('#set-exc-days', 6))),
                    exceptionRest: Math.max(1, Math.min(168, readInt('#set-exc-hours', 48))),
                    minRest: Math.max(0, Math.min(24, readInt('#set-rest', 12))),
                    reducedRestMin: Math.max(1, Math.min(24, readInt('#set-reduced-rest', 9))),
                    maxReducedRests: Math.max(0, Math.min(14, readInt('#set-max-reduced', 3))),
                };
                try {
                    const res = await G.api('saveSettings', { settings });
                    S.db.settings = res.db.settings;
                    S.cache = null;
                    S.rev++;
                    G.render();
                    G.toast('Reglas actualizadas');
                } catch (err) { G.toast('No se pudo guardar: ' + err.message, 'bad'); }
                return;
            }

            if (e.target.closest('[data-add-holiday]')) {
                const date = $('#holiday-date').value;
                const name = $('#holiday-name').value.trim() || 'Festivo';
                if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) { G.toast('Fecha no válida', 'bad'); return; }
                const rows = (S.db.holidays || []).map((x) => (typeof x === 'string' ? { date: x, name: 'Festivo' } : x));
                if (rows.some((x) => x.date === date)) { G.toast('Ese festivo ya existe', 'bad'); return; }
                rows.push({ date, name });
                await saveHolidays(rows);
                return;
            }

            const del = e.target.closest('[data-del-holiday]');
            if (del) {
                const rows = (S.db.holidays || []).map((x) => (typeof x === 'string' ? { date: x, name: 'Festivo' } : x))
                    .filter((x) => x.date !== del.dataset.delHoliday);
                await saveHolidays(rows);
                return;
            }

            if (e.target.closest('[data-holidays-year]')) {
                const rows = (S.db.holidays || []).map((x) => (typeof x === 'string' ? { date: x, name: 'Festivo' } : x))
                    .sort((a, b) => a.date.localeCompare(b.date));
                G.openModal({
                    title: 'Festivos del año',
                    subtitle: `${rows.length} días festivos registrados`,
                    wide: true,
                    body: `<div class="holiday-list" style="max-height:60vh">${rows.map((hol) => `<div class="holiday-row">
                        <b>${h(hol.date)}</b><span>${h(hol.name || 'Festivo')}</span>
                    </div>`).join('') || '<div class="empty">Sin festivos</div>'}</div>`,
                    footer: `<span class="spacer"></span><button type="button" class="btn" data-close>Cerrar</button>`,
                });
                return;
            }

            if (e.target.closest('[data-reset-month]')) {
                const password = await G.confirmPasswordAction(
                    'Limpiar ' + G.monthLabel(S.month),
                    `Se borrarán los turnos y descansos de <b>${G.monthLabel(S.month)}</b>. Las ausencias (VA, BA, AP, P, HS y R) se conservan.`,
                    { confirm: 'Limpiar mes' }
                );
                if (password === null) return;
                try {
                    await G.flushPending();
                    const res = await G.api('reset', { month: S.month, password });
                    S.db = res.db;
                    G.buildIndexes();
                    S.pending.clear();
                    S.cache = null;
                    S.rev++;
                    G.render();
                    G.toast('Mes limpiado');
                } catch (err) { G.toast('No se pudo limpiar: ' + err.message, 'bad'); }
                return;
            }

            if (e.target.closest('[data-reset-all]')) {
                const password = await G.confirmPasswordAction(
                    'Restaurar la plantilla vacía',
                    'Se borrarán conductores, vehículos, turnos, líneas, ausencias, asignaciones y los meses archivados.',
                    { confirm: 'Restaurar plantilla' }
                );
                if (password === null) return;
                try {
                    await G.flushPending();
                    const res = await G.api('reset', { password });
                    S.db = res.db;
                    G.buildIndexes();
                    S.pending.clear();
                    S.month = G.validMonth(res.db.settings?.currentMonth) ? res.db.settings.currentMonth : S.month;
                    S.cache = null;
                    S.rev++;
                    G.render();
                    G.toast('Plantilla vacía restaurada');
                } catch (err) { G.toast('No se pudo restaurar: ' + err.message, 'bad'); }
            }
        };

        view.onchange = async (e) => {
            if (G.canManageGroups === false) return;
            if (e.target.id === 'set-group-mode') {
                const previous = readGroupNames();
                const previousColors = readGroupColors();
                const previousModes = readGroupModes();
                if (e.target.value === 'multi') {
                    const count = await askGroupCount(Math.max(2, previous.length));
                    if (!count) {
                        // Cancelar la pregunta deja el modo como estaba.
                        e.target.value = 'single';
                        $('#group-count-field').style.display = 'none';
                        paintGroupNames(previous.slice(0, 1), previousColors.slice(0, 1), previousModes.slice(0, 1), true);
                        return;
                    }
                    $('#set-group-count').value = String(count);
                    $('#group-count-field').style.display = '';
                    paintGroupNames(
                        Array.from({ length: count }, (_, index) => previous[index] || `Grupo ${index + 1}`),
                        Array.from({ length: count }, (_, index) => groupColorAt(previousColors, index)),
                        Array.from({ length: count }, (_, index) => previousModes[index] || 'correturnos'),
                        true
                    );
                } else {
                    $('#group-count-field').style.display = 'none';
                    paintGroupNames(previous.slice(0, 1), previousColors.slice(0, 1), previousModes.slice(0, 1), true);
                }
                return;
            }
            if (e.target.id === 'set-group-count') {
                const count = Math.max(2, Math.min(GROUP_LIMIT, Math.trunc(Number(e.target.value)) || 2));
                e.target.value = String(count);
                const previous = readGroupNames();
                const previousColors = readGroupColors();
                const previousModes = readGroupModes();
                paintGroupNames(
                    Array.from({ length: count }, (_, index) => previous[index] || `Grupo ${index + 1}`),
                    Array.from({ length: count }, (_, index) => groupColorAt(previousColors, index)),
                    Array.from({ length: count }, (_, index) => previousModes[index] || 'correturnos'),
                    true
                );
                return;
            }
            if (e.target.matches('[data-group-assign-mode]')) {
                const index = Number(e.target.dataset.groupAssignMode);
                const hint = $(`[data-group-mode-hint="${index}"]`);
                if (hint) {
                    const stats = groupAssignStats();
                    const code = String(index + 1);
                    hint.textContent = `${groupUsage(code)} · ${groupModeHint(code, e.target.value, stats)}`;
                }
                return;
            }
        };
    }

    async function saveHolidays(rows) {
        try {
            const res = await G.api('saveHolidays', { holidays: rows });
            S.db = res.db;
            G.buildIndexes();
            S.cache = null;
            S.rev++;
            G.render();
            G.toast('Festivos actualizados');
        } catch (err) { G.toast('No se pudo guardar: ' + err.message, 'bad'); }
    }

    G.views.resumen = renderResumen;
    G.binders.resumen = bindResumen;
    G.views.ajustes = renderAjustes;
    G.binders.ajustes = bindAjustes;
})();
