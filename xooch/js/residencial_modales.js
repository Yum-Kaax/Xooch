function abrirModalAporte(btnOrForm, nombreOpt) {
    let clienteId = '';
    let nombre = '';

    if (btnOrForm && btnOrForm.dataset && btnOrForm.dataset.clienteId) {
        clienteId = btnOrForm.dataset.clienteId;
        nombre = btnOrForm.dataset.nombre || '';
    } else {
        const form = (btnOrForm && btnOrForm.tagName === 'FORM')
            ? btnOrForm
            : (btnOrForm ? btnOrForm.closest('form') : null);
        if (form) {
            const idInp = form.querySelector('input[name="cliente_id"], input[name="id_cliente"]');
            const nomInp = form.querySelector('input[name="nombre_cliente"]');
            if (idInp) clienteId = idInp.value;
            if (nomInp) nombre = nomInp.value;
        }
    }
    if (nombreOpt && String(nombreOpt).trim() !== '') {
        nombre = String(nombreOpt).trim();
    }
    if ((!nombre || nombre === 'Integrante') && btnOrForm && btnOrForm.closest) {
        const tr = btnOrForm.closest('tr');
        if (tr) {
            const firstTd = tr.querySelector('td');
            if (firstTd) {
                const rawLine = (firstTd.innerText || '').split('\n').map(x => x.trim()).filter(Boolean)[0] || '';
                if (rawLine) nombre = rawLine;
            }
        }
    }
    if (!nombre) nombre = 'Integrante';

    const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const tarifaGuardada = parseFloat(localStorage.getItem('rama_tarifa_residencial_default') || '150');
    const baseInicial = (!isNaN(tarifaGuardada) && tarifaGuardada > 0) ? tarifaGuardada : 150;

    Swal.fire({
        title: 'Agregar Aportación',
        html: `
            <div style="text-align:left; font-size:13.5px; color:#1e293b;">
                <div style="background:#f0f9ff; border:1px solid #bae6fd; border-radius:8px; padding:8px 12px; margin-bottom:12px; color:#0369a1;">
                    Integrante: <strong>${esc(nombre)}</strong>
                </div>

                <div class="row g-2 mb-2">
                    <div class="col-6">
                        <label class="form-label mb-1 fw-bold" style="color:#0f172a;">Monto mensual ($)</label>
                        <input type="number" id="swTarifaBase" class="form-control form-control-sm" step="0.01" min="0" value="${baseInicial}">
                    </div>
                    <div class="col-6">
                        <label class="form-label mb-1 fw-bold" style="color:#0f172a;">Meses a pagar</label>
                        <select id="swMeses" class="form-select form-select-sm">
                            <option value="1" selected>1 mes (30 días)</option>
                            <option value="2">2 meses (60 días)</option>
                            <option value="3">3 meses (90 días)</option>
                            <option value="4">4 meses (120 días)</option>
                            <option value="6">6 meses (180 días)</option>
                            <option value="12">12 meses (365 días)</option>
                        </select>
                    </div>
                </div>

                <div class="mb-2">
                    <label class="form-label mb-1 fw-bold" style="color:#b91c1c;">Descuento ($)</label>
                    <input type="number" id="swDescuento" class="form-control form-control-sm" step="0.01" min="0" value="0">
                </div>

                <div class="mb-2">
                    <label class="form-label mb-1 fw-bold" style="color:#334155;">Motivo del descuento (opcional)</label>
                    <input type="text" id="swMotivoDesc" class="form-control form-control-sm" placeholder="Ej. Apoyo solidario, acuerdo comunitario...">
                </div>

                <div class="mb-3">
                    <label class="form-label mb-1 fw-bold" style="color:#334155;">Nota / Observación (opcional)</label>
                    <input type="text" id="swNotas" class="form-control form-control-sm" placeholder="Ej. Pago adelantado, cooperación para antena...">
                </div>

                <div style="background:#ecfdf5; border:1.5px solid #10b981; border-radius:8px; padding:10px 12px; display:flex; justify-content:space-between; align-items:center;">
                    <div>
                        <div style="font-size:12px; color:#065f46; font-weight:600;">Total a acreditar</div>
                        <div style="font-size:11.5px; color:#047857;" id="swDiasPreview">Vigencia: +30 días</div>
                    </div>
                    <strong style="font-size:20px; color:#047857;" id="swTotalPreview">$${baseInicial.toFixed(2)}</strong>
                </div>
            </div>
        `,
        showCancelButton: true,
        confirmButtonColor: '#198754',
        cancelButtonColor: '#6c757d',
        confirmButtonText: 'Guardar Aporte',
        cancelButtonText: 'Cancelar',
        didOpen: () => {
            const inpTarifa = document.getElementById('swTarifaBase');
            if (inpTarifa) {
                inpTarifa.focus();
                inpTarifa.select();
            }
            const recalc = () => {
                const tb = parseFloat(document.getElementById('swTarifaBase').value) || 0;
                const ms = parseInt(document.getElementById('swMeses').value, 10) || 1;
                const ds = parseFloat(document.getElementById('swDescuento').value) || 0;
                const tot = Math.max(0, (tb * ms) - ds);
                document.getElementById('swTotalPreview').textContent = '$' + tot.toFixed(2);
                document.getElementById('swDiasPreview').textContent = 'Vigencia: +' + (ms * 30) + ' días (' + ms + (ms === 1 ? ' mes)' : ' meses)');
            };
            ['swTarifaBase', 'swMeses', 'swDescuento'].forEach(id => {
                const el = document.getElementById(id);
                if (el) {
                    el.addEventListener('input', recalc);
                    el.addEventListener('change', recalc);
                }
            });
        }
    }).then((result) => {
        if (!result.isConfirmed) return;

        const tbVal = parseFloat(document.getElementById('swTarifaBase').value) || 0;
        const msVal = parseInt(document.getElementById('swMeses').value, 10) || 1;
        const dsVal = parseFloat(document.getElementById('swDescuento').value) || 0;
        const totVal = Math.max(0, (tbVal * msVal) - dsVal);

        if (tbVal > 0) {
            localStorage.setItem('rama_tarifa_residencial_default', String(tbVal));
        }

        const postForm = document.createElement('form');
        postForm.method = 'POST';
        postForm.action = window.location.pathname + window.location.search;

        const campos = {
            registrar_aportacion: '1',
            cliente_id: clienteId,
            id_cliente: clienteId,
            nombre_cliente: nombre,
            monto_aporte: totVal.toFixed(2),
            tarifa_base: tbVal.toFixed(2),
            meses_pagados: String(msVal),
            descuento: dsVal.toFixed(2),
            motivo_descuento: document.getElementById('swMotivoDesc').value || '',
            aportacion_extra: '0',
            notas: document.getElementById('swNotas').value || ''
        };

        Object.entries(campos).forEach(([k, v]) => {
            const inp = document.createElement('input');
            inp.type = 'hidden';
            inp.name = k;
            inp.value = v;
            postForm.appendChild(inp);
        });

        document.body.appendChild(postForm);
        postForm.submit();
    });
}
window.confirmarAportacion = abrirModalAporte;

function confirmarEliminarUsuario(btn) {
    const clienteId = btn?.dataset?.clienteId || '';
    const nombre = btn?.dataset?.nombre || 'este usuario';
    Swal.fire({
        title: '¿Eliminar usuario?',
        html: `Se eliminará a <strong>${nombre}</strong> de la red residencial.`,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#dc3545',
        cancelButtonColor: '#6c757d',
        confirmButtonText: 'Sí, eliminar',
        cancelButtonText: 'Cancelar'
    }).then((res) => {
        if (!res.isConfirmed) return;
        const postForm = document.createElement('form');
        postForm.method = 'POST';
        postForm.action = window.location.pathname + window.location.search;
        [['eliminar_cliente', clienteId], ['cliente_id', clienteId]].forEach(([k, v]) => {
            const inp = document.createElement('input');
            inp.type = 'hidden';
            inp.name = k;
            inp.value = v;
            postForm.appendChild(inp);
        });
        document.body.appendChild(postForm);
        postForm.submit();
    });
}

function seleccionarYEnviarNota(elOrId, emailOpt) {
    let idPago = '';
    let emailDestino = '';

    if (elOrId && typeof elOrId === 'object' && elOrId.dataset) {
        idPago = elOrId.dataset.idPago || '';
        emailDestino = elOrId.dataset.email || '';
    } else {
        idPago = String(elOrId || '');
        emailDestino = String(emailOpt || '');
    }

    const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const correoTxt = emailDestino.trim() !== ''
        ? `<div style="margin-bottom:8px; color:#334155;">Se enviará el <strong>Comprobante Detallado (PDF)</strong> al correo:<br><strong style="color:#0284c7;">${esc(emailDestino)}</strong></div>`
        : `<div style="margin-bottom:8px; color:#334155;">Se enviará el <strong>Comprobante Detallado (PDF)</strong> al correo registrado del integrante.</div>`;

    Swal.fire({
        title: '¿Enviar comprobante PDF?',
        icon: 'question',
        html: `<div style="text-align:center; font-size:14px;">${correoTxt}</div>`,
        showCancelButton: true,
        confirmButtonColor: '#0284c7',
        cancelButtonColor: '#6c757d',
        confirmButtonText: 'Sí, enviar PDF',
        cancelButtonText: 'Cancelar'
    }).then((result) => {
        if (!result.isConfirmed) return;

        Swal.fire({
            title: 'Generando y enviando PDF...',
            text: 'Adjuntando Comprobante Detallado de Aportación Solidaria',
            allowOutsideClick: false,
            didOpen: () => Swal.showLoading()
        });

        const fd = new FormData();
        fd.append('id_pago', idPago);
        fd.append('tipo_nota', 'detallado');

        fetch('enviar_recibo_email.php', { method: 'POST', body: fd })
            .then(r => r.text())
            .then(resp => {
                if (resp.trim() === 'success') {
                    Swal.fire({
                        icon: 'success',
                        title: 'Comprobante PDF Enviado',
                        text: 'Se envió el Comprobante Detallado en PDF al correo del integrante.',
                        confirmButtonColor: '#0284c7'
                    });
                } else {
                    Swal.fire({
                        icon: 'error',
                        title: 'No se pudo enviar',
                        html: resp || 'Respuesta vacía del servidor.',
                        confirmButtonColor: '#0284c7'
                    });
                }
            })
            .catch(err => {
                Swal.fire({ icon: 'error', title: 'Error de red', text: String(err) });
            });
    });
}
window.reenviarNota = seleccionarYEnviarNota;
window.reenviarEmail = seleccionarYEnviarNota;
window.reenviarRecibo = seleccionarYEnviarNota;

/* === RAMA_MODALES_RESTORE_START === */
(function () {
    const CFG = {
        paramAccion: 'accion',
        paramId: 'id_cliente',
        acciones: []
    };

    function elegirAccion(candidatas, defecto) {
        for (let i = 0; i < candidatas.length; i++) {
            if (CFG.acciones.indexOf(candidatas[i]) !== -1) return candidatas[i];
        }
        return defecto;
    }

    if (!document.getElementById('rama-animal-alerts-css')) {
        const st = document.createElement('style');
        st.id = 'rama-animal-alerts-css';
        st.textContent = `
            .swal2-popup:not(.swal2-loading) .swal2-actions:not(.swal2-loading) .swal2-loader { display: none !important; }
            .swal2-actions.swal2-loading .swal2-loader.rama-jaguar-active,
            .swal2-popup.swal2-loading .swal2-loader.rama-jaguar-active {
                border: 0 !important; border-radius: 0 !important; width: 260px !important; height: 72px !important;
                margin: 12px auto 4px auto !important; animation: none !important; background: transparent !important;
                display: flex !important; align-items: center !important; justify-content: center !important; overflow: visible !important;
            }
            .rama-jaguar-trail { position: relative; width: 252px; height: 66px; }
            .rama-jaguar-paw { position: absolute; width: 36px; height: 36px; opacity: 0; color: #0f766e; animation: ramaJaguarWalk 1.8s infinite ease-in-out; }
            .rama-jaguar-paw.paw-amber { color: #b45309; }
            .rama-jaguar-paw.p1 { left: 6px; top: 4px; --rot: 74deg; animation-delay: 0.00s; }
            .rama-jaguar-paw.p2 { left: 57px; top: 28px; --rot: 100deg; animation-delay: 0.28s; }
            .rama-jaguar-paw.p3 { left: 108px; top: 4px; --rot: 74deg; animation-delay: 0.56s; }
            .rama-jaguar-paw.p4 { left: 159px; top: 28px; --rot: 100deg; animation-delay: 0.84s; }
            .rama-jaguar-paw.p5 { left: 210px; top: 4px; --rot: 74deg; animation-delay: 1.12s; }
            @keyframes ramaJaguarWalk {
                0% { opacity: 0; transform: rotate(var(--rot)) scale(0.68); }
                15% { opacity: 1; transform: rotate(var(--rot)) scale(1.08); }
                30% { opacity: 0.95; transform: rotate(var(--rot)) scale(1.00); }
                68% { opacity: 0.28; transform: rotate(var(--rot)) scale(0.96); }
                86%, 100% { opacity: 0; transform: rotate(var(--rot)) scale(0.90); }
            }
            .swal2-icon.swal2-icon-show.rama-animal-icon {
                border: 0 !important; background: transparent !important; width: 102px !important; height: 102px !important;
                margin: 12px auto 6px auto !important; overflow: visible !important; box-shadow: none !important; animation: none !important;
            }
            .swal2-icon.swal2-icon-show.rama-animal-icon::before,
            .swal2-icon.swal2-icon-show.rama-animal-icon::after { display: none !important; content: none !important; }
            .rama-animal-badge-wrap { width: 98px; height: 98px; display: flex; align-items: center; justify-content: center; }
            .anim-wing { transform-box: fill-box; transform-origin: 80% 35%; animation: ramaWingFlap 0.95s ease-in-out infinite; }
            .anim-tail-bird { transform-box: fill-box; transform-origin: 85% 15%; animation: ramaTailSway 1.7s ease-in-out infinite; }
            .anim-ear-l { transform-box: fill-box; transform-origin: 75% 75%; animation: ramaEarTwitchL 2.1s ease-in-out infinite; }
            .anim-ear-r { transform-box: fill-box; transform-origin: 25% 75%; animation: ramaEarTwitchR 2.1s ease-in-out infinite; }
            .anim-eyes-scan { transform-box: fill-box; transform-origin: center; animation: ramaEyesScan 2.4s ease-in-out infinite; }
            .anim-blink { transform-box: fill-box; transform-origin: center; animation: ramaBlink 3.2s ease-in-out infinite; }
            .anim-monkey-head { transform-box: fill-box; transform-origin: 50% 65%; animation: ramaMonkeyHeadTilt 1.9s ease-in-out infinite; }
            .anim-beak-lower { transform-box: fill-box; transform-origin: 10% 20%; animation: ramaBeakChatter 1.5s ease-in-out infinite; }
            @keyframes ramaWingFlap { 0%, 100% { transform: rotate(0deg); } 50% { transform: rotate(-16deg); } }
            @keyframes ramaTailSway { 0%, 100% { transform: rotate(0deg); } 50% { transform: rotate(9deg); } }
            @keyframes ramaEarTwitchL { 0%, 75%, 100% { transform: rotate(0deg); } 82% { transform: rotate(-13deg); } }
            @keyframes ramaEarTwitchR { 0%, 75%, 100% { transform: rotate(0deg); } 82% { transform: rotate(13deg); } }
            @keyframes ramaEyesScan { 0%, 100% { transform: translateX(0); } 30% { transform: translateX(-1.8px); } 70% { transform: translateX(1.8px); } }
            @keyframes ramaBlink { 0%, 44%, 52%, 100% { transform: scaleY(1); } 48% { transform: scaleY(0.12); } }
            @keyframes ramaMonkeyHeadTilt { 0%, 100% { transform: rotate(0deg); } 35% { transform: rotate(-8deg); } 72% { transform: rotate(7deg); } }
            @keyframes ramaBeakChatter { 0%, 65%, 100% { transform: rotate(0deg); } 78% { transform: rotate(14deg); } }
        `;
        document.head.appendChild(st);
    }

    const pawSvg = '<svg viewBox="0 0 64 64" width="36" height="36" fill="currentColor"><path d="M20 45 C16.5 45 14.5 41.8 15.8 37.5 C17.8 31.2 24 27 32 27 C40 27 46.2 31.2 48.2 37.5 C49.5 41.8 47.5 45 44 45 C41 45 39 42.8 37 42.8 C35 42.8 34 45 32 45 C30 45 29 42.8 27 42.8 C25 42.8 23 45 20 45 Z"/><ellipse cx="13.5" cy="24.5" rx="4.4" ry="6.0" transform="rotate(-24 13.5 24.5)"/><ellipse cx="24.8" cy="16.8" rx="4.6" ry="6.4" transform="rotate(-8 24.8 16.8)"/><ellipse cx="39.2" cy="16.8" rx="4.6" ry="6.4" transform="rotate(8 39.2 16.8)"/><ellipse cx="50.5" cy="24.5" rx="4.4" ry="6.0" transform="rotate(24 50.5 24.5)"/></svg>';
    const trailHtml = '<div class="rama-jaguar-trail"><span class="rama-jaguar-paw p1">' + pawSvg + '</span><span class="rama-jaguar-paw paw-amber p2">' + pawSvg + '</span><span class="rama-jaguar-paw p3">' + pawSvg + '</span><span class="rama-jaguar-paw paw-amber p4">' + pawSvg + '</span><span class="rama-jaguar-paw p5">' + pawSvg + '</span></div>';

    const animalSvgs = {
        success: '<div class="rama-animal-badge-wrap"><svg viewBox="0 0 88 88" width="94" height="94"><circle cx="42" cy="42" r="35" fill="#ecfdf5" stroke="#34d399" stroke-width="2.5"/><g class="anim-tail-bird"><path d="M25 47 C18 54 15 63 18 71 C23 66 27 60 32 56 Z" fill="#0d9488"/></g><path d="M25 46 C24 31 33 22 44 22 C54 22 60 30 59 42 C58 53 50 61 39 61 C30 61 25 55 25 46 Z" fill="#059669"/><path d="M36 47 C36 41 42 38 48 40 C51 46 48 55 41 56 C37 56 36 52 36 47 Z" fill="#dc2626"/><g class="anim-wing"><path d="M28 41 C26 35 33 32 39 36 C41 42 37 49 31 48 C28 47 28 44 28 41 Z" fill="#047857"/></g><ellipse cx="47" cy="34" rx="6.8" ry="5.8" fill="#ffffff"/><g class="anim-blink"><circle cx="48" cy="34" r="3.1" fill="#064e3b"/></g><path d="M54 35 C63 35 67 40 64 46 C60 43 56 43 53 44 Z" fill="#f59e0b"/><circle cx="67" cy="67" r="14" fill="#10b981" stroke="#ffffff" stroke-width="3"/><path d="M61 67.5 L65.2 71.5 L73.5 63" fill="none" stroke="#ffffff" stroke-width="3.2" stroke-linecap="round"/></svg></div>',
        warning: '<div class="rama-animal-badge-wrap"><svg viewBox="0 0 88 88" width="94" height="94"><circle cx="42" cy="42" r="35" fill="#fffbeb" stroke="#fbbf24" stroke-width="2.5"/><g class="anim-ear-l"><circle cx="25" cy="26" r="7.5" fill="#d97706"/></g><g class="anim-ear-r"><circle cx="59" cy="26" r="7.5" fill="#d97706"/></g><path d="M22 42 C22 29 30 22 42 22 C54 22 62 29 62 42 C62 54 53 62 42 62 C31 62 22 54 22 42 Z" fill="#f59e0b"/><ellipse cx="34" cy="39" rx="4.4" ry="3.5" fill="#ffffff"/><ellipse cx="50" cy="39" rx="4.4" ry="3.5" fill="#ffffff"/><g class="anim-eyes-scan"><circle cx="34.5" cy="39" r="2.1" fill="#451a03"/><circle cx="49.5" cy="39" r="2.1" fill="#451a03"/></g><ellipse cx="42" cy="51" rx="9" ry="7" fill="#fef3c7"/><path d="M38.5 47.5 L45.5 47.5 L42 51.5 Z" fill="#78350f"/><circle cx="67" cy="67" r="14" fill="#f59e0b" stroke="#ffffff" stroke-width="3"/><path d="M67 60 L67 68" stroke="#ffffff" stroke-width="3.4" stroke-linecap="round"/><circle cx="67" cy="73.2" r="2" fill="#ffffff"/></svg></div>',
        error: '<div class="rama-animal-badge-wrap"><svg viewBox="0 0 88 88" width="94" height="94"><circle cx="42" cy="42" r="35" fill="#fef2f2" stroke="#f87171" stroke-width="2.5"/><g class="anim-ear-l"><path d="M23 22 L32 29 L24 35 Z" fill="#991b1b"/></g><g class="anim-ear-r"><path d="M61 22 L52 29 L60 35 Z" fill="#991b1b"/></g><ellipse cx="42" cy="44" rx="19" ry="20" fill="#b91c1c"/><circle cx="34.5" cy="39" r="7.5" fill="#ffffff"/><circle cx="49.5" cy="39" r="7.5" fill="#ffffff"/><g class="anim-blink"><circle cx="34.5" cy="39" r="3.4" fill="#450a0a"/><circle cx="49.5" cy="39" r="3.4" fill="#450a0a"/></g><path d="M39 44 L45 44 L42 50 Z" fill="#f59e0b"/><circle cx="67" cy="67" r="14" fill="#ef4444" stroke="#ffffff" stroke-width="3"/><path d="M62.5 62.5 L71.5 71.5 M71.5 62.5 L62.5 71.5" stroke="#ffffff" stroke-width="3.2" stroke-linecap="round"/></svg></div>',
        question: '<div class="rama-animal-badge-wrap"><svg viewBox="0 0 88 88" width="94" height="94"><circle cx="42" cy="42" r="35" fill="#f0f9ff" stroke="#38bdf8" stroke-width="2.5"/><g class="anim-monkey-head"><circle cx="21" cy="41" r="6.5" fill="#0369a1"/><circle cx="63" cy="41" r="6.5" fill="#0369a1"/><circle cx="42" cy="42" r="18" fill="#0284c7"/><path d="M29 41 C29 34 35 32 42 35 C49 32 55 34 55 41 C56 50 50 56 42 56 C34 56 28 50 29 41 Z" fill="#e0f2fe"/><circle cx="36" cy="40" r="2.7" fill="#0c4a6e"/><circle cx="48" cy="40" r="2.7" fill="#0c4a6e"/><path d="M37 48.5 Q42 52.5 47 48.5" fill="none" stroke="#0c4a6e" stroke-width="2.2" stroke-linecap="round"/></g><circle cx="67" cy="67" r="14" fill="#0284c7" stroke="#ffffff" stroke-width="3"/><path d="M63.8 63.5 C63.8 61 65.5 59.8 67.3 59.8 C69.2 59.8 70.6 61 70.6 62.7 C70.6 64.5 67.2 65.3 67.2 67.8" fill="none" stroke="#ffffff" stroke-width="2.8" stroke-linecap="round"/><circle cx="67.2" cy="72.4" r="1.8" fill="#ffffff"/></svg></div>',
        info: '<div class="rama-animal-badge-wrap"><svg viewBox="0 0 88 88" width="94" height="94"><circle cx="42" cy="42" r="35" fill="#f0fdfa" stroke="#2dd4bf" stroke-width="2.5"/><path d="M24 58 C24 37 31 24 42 24 C48 24 52 28 52 35 L52 58 Z" fill="#0f766e"/><path d="M36 39 C43 39 48 44 48 53 L36 53 Z" fill="#fef08a"/><circle cx="43" cy="33" r="4.5" fill="#ffffff"/><circle cx="43.8" cy="33" r="2.2" fill="#134e4a"/><path d="M49 30 C61 30 68 34 68 41 L49 41 Z" fill="#f59e0b"/><g class="anim-beak-lower"><path d="M49 41 L66 41 C64 44.5 57 45.5 49 44.5 Z" fill="#10b981"/></g><circle cx="67" cy="67" r="14" fill="#0d9488" stroke="#ffffff" stroke-width="3"/><circle cx="67" cy="61.5" r="1.9" fill="#ffffff"/><path d="M67 66 L67 73.5" stroke="#ffffff" stroke-width="3.2" stroke-linecap="round"/></svg></div>'
    };

    function decorarSwal() {
        const popup = document.querySelector('.swal2-popup');
        if (!popup) return;
        const isLoading = popup.classList.contains('swal2-loading') || !!popup.querySelector('.swal2-actions.swal2-loading');
        const loader = popup.querySelector('.swal2-loader');
        if (loader) {
            if (isLoading && !loader.classList.contains('rama-jaguar-active')) {
                loader.classList.add('rama-jaguar-active');
                loader.innerHTML = trailHtml;
            } else if (!isLoading && loader.classList.contains('rama-jaguar-active')) {
                loader.classList.remove('rama-jaguar-active');
                loader.innerHTML = '';
            }
        }
        const iconEl = popup.querySelector('.swal2-icon.swal2-icon-show');
        if (iconEl) {
            let tipo = '';
            if (iconEl.classList.contains('swal2-success')) tipo = 'success';
            else if (iconEl.classList.contains('swal2-warning')) tipo = 'warning';
            else if (iconEl.classList.contains('swal2-error')) tipo = 'error';
            else if (iconEl.classList.contains('swal2-question')) tipo = 'question';
            else if (iconEl.classList.contains('swal2-info')) tipo = 'info';
            if (tipo && iconEl.getAttribute('data-rama-animal') !== tipo) {
                iconEl.setAttribute('data-rama-animal', tipo);
                iconEl.classList.add('rama-animal-icon');
                iconEl.innerHTML = animalSvgs[tipo];
            }
        }
    }

    if (window.Swal && !window.Swal.__ramaAnimalHooked) {
        window.Swal.__ramaAnimalHooked = true;
        const origFire = window.Swal.fire.bind(window.Swal);
        window.Swal.fire = function () {
            const r = origFire.apply(this, arguments);
            requestAnimationFrame(decorarSwal);
            setTimeout(decorarSwal, 25);
            return r;
        };
        const origShowLoading = window.Swal.showLoading.bind(window.Swal);
        window.Swal.showLoading = function () {
            const r = origShowLoading.apply(this, arguments);
            requestAnimationFrame(decorarSwal);
            setTimeout(decorarSwal, 25);
            return r;
        };
    }

    function enviarPostResidencial(datos) {
        const form = document.createElement('form');
        form.method = 'POST';
        form.action = window.location.href;
        Object.keys(datos).forEach(function (k) {
            const inp = document.createElement('input');
            inp.type = 'hidden';
            inp.name = k;
            inp.value = datos[k];
            form.appendChild(inp);
        });
        document.body.appendChild(form);
        form.submit();
    }

    if (typeof window.mostrarCarga !== 'function') {
        window.mostrarCarga = function (titulo, subtitulo) {
            if (!window.Swal) return;
            window.Swal.fire({
                title: titulo || 'Procesando solicitud...',
                text: subtitulo || 'Por favor espera un momento',
                allowOutsideClick: false,
                showConfirmButton: false,
                didOpen: function () {
                    window.Swal.showLoading();
                    decorarSwal();
                }
            });
        };
    }

    if (typeof window.confirmarToggleNotificaciones !== 'function') {
        window.confirmarToggleNotificaciones = function (id, arg2, arg3) {
            const nombre = (typeof arg2 === 'string' && isNaN(Number(arg2))) ? arg2 : 'este integrante';
            const estadoActual = (typeof arg3 !== 'undefined') ? Number(arg3) : (typeof arg2 === 'number' || !isNaN(Number(arg2)) ? Number(arg2) : 1);
            const nuevoEstado = estadoActual === 1 ? 0 : 1;
            const acc = elegirAccion(['toggle_notificaciones', 'cambiar_notificaciones', 'notificaciones'], 'toggle_notificaciones');

            window.Swal.fire({
                title: nuevoEstado === 1 ? '¿Activar notificaciones?' : '¿Desactivar notificaciones?',
                text: (nuevoEstado === 1 ? 'Se enviarán avisos por correo a ' : 'Se pausarán los avisos por correo para ') + nombre + '.',
                icon: 'question',
                showCancelButton: true,
                confirmButtonText: nuevoEstado === 1 ? 'Sí, activar' : 'Sí, desactivar',
                cancelButtonText: 'Cancelar'
            }).then(function (res) {
                if (res.isConfirmed) {
                    window.mostrarCarga('Actualizando notificaciones...', 'Guardando preferencia del integrante');
                    const payload = {};
                    payload[CFG.paramAccion] = acc;
                    payload[CFG.paramId] = id;
                    payload.cliente_id = id;
                    payload.id_cliente = id;
                    payload.notificaciones = nuevoEstado;
                    payload.estado = nuevoEstado;
                    enviarPostResidencial(payload);
                }
            });
        };
    }

    if (typeof window.editarEmail !== 'function') {
        window.editarEmail = function (id, arg2, arg3) {
            let nombre = 'Integrante';
            let correoActual = '';
            if (typeof arg3 === 'string') {
                nombre = arg2 || 'Integrante';
                correoActual = arg3;
            } else if (typeof arg2 === 'string') {
                if (arg2.indexOf('@') !== -1) correoActual = arg2;
                else nombre = arg2;
            }
            const acc = elegirAccion(['editar_email', 'actualizar_email', 'editar_correo', 'actualizar_correo'], 'editar_email');

            window.Swal.fire({
                title: 'Editar correo electrónico',
                text: 'Integrante: ' + nombre,
                input: 'email',
                inputValue: correoActual,
                inputPlaceholder: 'correo@ejemplo.com',
                icon: 'info',
                showCancelButton: true,
                confirmButtonText: 'Guardar correo',
                cancelButtonText: 'Cancelar',
                inputValidator: function (val) {
                    if (!val || val.indexOf('@') === -1) return 'Ingresa un correo electrónico válido.';
                }
            }).then(function (res) {
                if (res.isConfirmed && res.value) {
                    window.mostrarCarga('Actualizando correo...', 'Guardando cambios en el nodo');
                    const payload = {};
                    payload[CFG.paramAccion] = acc;
                    payload[CFG.paramId] = id;
                    payload.cliente_id = id;
                    payload.id_cliente = id;
                    payload.email = res.value.trim();
                    payload.correo = res.value.trim();
                    enviarPostResidencial(payload);
                }
            });
        };
    }

    if (typeof window.confirmarPausa !== 'function') {
        window.confirmarPausa = function (id, nombre) {
            const acc = elegirAccion(['pausar_cliente', 'pausar', 'cortar_servicio', 'cortar', 'suspender'], 'pausar');
            window.Swal.fire({
                title: '¿Cortar / pausar servicio?',
                text: 'Se suspenderá temporalmente el acceso residencial de ' + (nombre || 'este integrante') + '.',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#d97706',
                confirmButtonText: 'Sí, cortar servicio',
                cancelButtonText: 'Cancelar'
            }).then(function (res) {
                if (res.isConfirmed) {
                    window.mostrarCarga('Cortando servicio...', 'Aplicando suspensión en el nodo');
                    const payload = {};
                    payload[CFG.paramAccion] = acc;
                    payload[CFG.paramId] = id;
                    payload.cliente_id = id;
                    payload.id_cliente = id;
                    enviarPostResidencial(payload);
                }
            });
        };
    }

    if (typeof window.confirmarReanudar !== 'function') {
        window.confirmarReanudar = function (id, nombre) {
            const acc = elegirAccion(['reanudar_cliente', 'reanudar', 'activar_servicio', 'activar'], 'reanudar');
            window.Swal.fire({
                title: '¿Reanudar servicio residencial?',
                text: 'Se restablecerá el acceso a internet de ' + (nombre || 'este integrante') + '.',
                icon: 'question',
                showCancelButton: true,
                confirmButtonColor: '#059669',
                confirmButtonText: 'Sí, reanudar',
                cancelButtonText: 'Cancelar'
            }).then(function (res) {
                if (res.isConfirmed) {
                    window.mostrarCarga('Reanudando servicio...', 'Restableciendo conexión del integrante');
                    const payload = {};
                    payload[CFG.paramAccion] = acc;
                    payload[CFG.paramId] = id;
                    payload.cliente_id = id;
                    payload.id_cliente = id;
                    enviarPostResidencial(payload);
                }
            });
        };
    }
})();
/* === RAMA_MODALES_RESTORE_END === */

/* === RAMA_JS_DELETE_ONLY_APP_START === */
(function () {
    var params = new URLSearchParams(window.location.search);
    var resDel = params.get('rama_del_res');
    if (resDel) {
        params.delete('rama_del_res');
        var cleanUrl = window.location.pathname + (params.toString() ? '?' + params.toString() : '');
        window.history.replaceState({}, document.title, cleanUrl);
        if (window.Swal) {
            if (resDel === 'ok') {
                window.Swal.fire({
                    title: 'Usuario eliminado',
                    text: 'Se eliminó correctamente de la aplicación (su registro en MikroTik sigue intacto).',
                    icon: 'success',
                    timer: 2600,
                    showConfirmButton: false
                });
            } else {
                window.Swal.fire({
                    title: 'No se pudo borrar el registro',
                    text: 'Diagnóstico: ' + resDel,
                    icon: 'warning'
                });
            }
        }
    }
})();

window.confirmarEliminarUsuario = function () {
    var args = Array.prototype.slice.call(arguments);
    var nombre = '';
    var domIp = '';
    var domId = '';

    for (var i = 0; i < args.length; i++) {
        if (typeof args[i] === 'string' && isNaN(Number(args[i])) && args[i].indexOf('.') === -1) {
            nombre = args[i].trim();
        }
    }

    // Extraer IP, nombre y data-id desde la fila de la tabla donde se hizo clic
    var triggerEl = (window.event && window.event.target) ? window.event.target : document.activeElement;
    if (triggerEl && triggerEl.closest) {
        var btnEl = triggerEl.closest('button, a');
        if (btnEl && btnEl.dataset && btnEl.dataset.id) domId = btnEl.dataset.id;
        var rowEl = triggerEl.closest('tr, .user-row, .card');
        if (rowEl) {
            if (!domId && rowEl.dataset && rowEl.dataset.id) domId = rowEl.dataset.id;
            var rowText = rowEl.innerText || '';
            var mIp = rowText.match(/\b(?:\d{1,3}\.){3}\d{1,3}\b/);
            if (mIp) domIp = mIp[0];
            if (!nombre) {
                var firstCell = rowEl.querySelector('td, .user-name, strong, b');
                if (firstCell) {
                    var lines = (firstCell.innerText || '').split('\n').map(function (s) { return s.trim(); }).filter(Boolean);
                    if (lines.length > 0 && !/^\d+\.\d+\.\d+\.\d+$/.test(lines[0])) {
                        nombre = lines[0];
                    }
                }
            }
        }
    }

    var etiqueta = nombre ? ('"' + nombre + '"') : 'este usuario';

    function enviarBorradoLocal() {
        if (typeof window.mostrarCarga === 'function') {
            window.mostrarCarga('Eliminando de la aplicación...', 'Conservando registro en MikroTik');
        }
        var form = document.createElement('form');
        form.method = 'POST';
        form.action = window.location.href;
        var campos = [['rama_eliminar_solo_app', '1']];
        if (domId) campos.push(['dom_id', String(domId)]);
        if (nombre) campos.push(['dom_nombre', String(nombre)]);
        if (domIp) campos.push(['dom_ip', String(domIp)]);
        for (var j = 0; j < args.length; j++) {
            campos.push(['arg' + j, String(args[j])]);
        }
        for (var k = 0; k < campos.length; k++) {
            var input = document.createElement('input');
            input.type = 'hidden';
            input.name = campos[k][0];
            input.value = campos[k][1];
            form.appendChild(input);
        }
        document.body.appendChild(form);
        form.submit();
    }

    if (!window.Swal) {
        if (window.confirm('¿Eliminar a ' + etiqueta + ' únicamente de la aplicación? (No se eliminará de MikroTik)')) {
            enviarBorradoLocal();
        }
        return;
    }

    window.Swal.fire({
        title: '¿Eliminar usuario de la aplicación?',
        text: 'Se borrará a ' + etiqueta + ' únicamente del panel local. Su registro en MikroTik NO será modificado.',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#dc2626',
        confirmButtonText: 'Sí, eliminar solo en la app',
        cancelButtonText: 'Cancelar'
    }).then(function (res) {
        if (res.isConfirmed) {
            enviarBorradoLocal();
        }
    });
};
/* === RAMA_JS_DELETE_ONLY_APP_END === */
