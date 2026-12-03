/* =========================================================
   ESAT — Panel Docente: datos del servidor y guardado
   - Lee window.DOC_SERVIDOR, que cada vista pone con @json (PanelDocenteService::datos): los grupos que
     el docente tiene a cargo, con horario, módulos (fechas calculadas por CalificacionService) y
     estudiantes, más la asistencia y las notas ya registradas.
   - Deriva lo que muestran las pantallas con las mismas reglas de AsistenciaService y
     CalificacionService (clases dictadas, % de asistencia, estados de nota) y lo vuelve a calcular
     después de cada guardado, sin recargar la página.
   - Guarda con fetch a docente.asistencia.guardar y docente.notas.guardar; el servidor valida lo mismo
     (AsistenciaRequest, NotasRequest) y responde con el mensaje para el docente.

   Lo que expone:
     DOC_DATOS.hoy            'AAAA-MM-DD'
     DOC_DATOS.grupos[]       { id, codigo, nombre, programa, escuela, jornada, estado, soloConsulta,
                                aCargo{desde, hasta, ultimo}|null (grupo que ya no tiene: solo las clases de esas fechas),
                                inicio, fin, cupo, horario[{dia, diaIso, ini, fin}],
                                modulos[{id, nombre, horas, ini, fin, estado}], moduloActual,
                                clases[{fecha, dia, ini, fin, estado}], sinRegistrar['AAAA-MM-DD'],
                                estudiantes[...], activos, graduados, pct, bajoMinimo,
                                modulosSinNota[{modulo, faltan}], porHabilitar }
       estudiante:            { id, matriculaId, nombres, apellidos, tipoDoc, documento, edad, menor, telefono,
                                contacto{nombre, celular, parentesco}|null, matricula{codigo, fecha, estado, estadoFecha},
                                desde, hasta, ventanas[{desde, hasta}], asistencia{P, T, A, E, pct, situacion},
                                (estado "trasladado" = se cambió a otro grupo: su paso por este queda de consulta)
                                notas{moduloId: {n, h, estado}}, promedio }
       clase.estado:          registrada · sin_registrar · hoy (todavía no termina) · futura · festivo (sin asistencia
                              tomada: no cuenta) · sin_clase (el docente marcó "No hubo clase"); clase.festivo = su nombre,
                              clase.motivo = por qué no hubo clase (27-11-2026, Curso::claseEn)
       nota.estado:           aprobado · habilito · por_habilitar · reprobado · repite · repitio · sin_nota · no_cursado ·
                              por_iniciar; nota.final y nota.marca ('H' habilitó, 'R' repitió). Repetición (01-12-2026): quien
                              repite aquí un módulo trae matricula.estado "repite" y repite{módulo: {id, nota, vigente}}; su
                              nota de ese módulo (esRep) no lleva habilitación. rep = la repetición de un módulo que perdió aquí.
     DOC_DATOS.planilla(grupo, fecha)  estudiantes que deben aparecer en la lista de esa clase
     DOC_DATOS.registros(grupoId, fecha)  { estudianteId: {estado, motivo} } o null
     DOC_DATOS.estadoNota(n, h) · notaFinal(n, h) · porcentaje(asistio, falto) · situacion(pct)
     DOC_DATOS.APRUEBA (3.0) · MINIMO (80) · ESTADOS_ASISTENCIA
     DOC_API.guardarAsistencia(grupoId, fecha, {estId: {estado, motivo}})  → Promise {ok, mensaje}
     DOC_API.guardarNotas(grupoId, moduloId, {estId: {n, h}})               → Promise {ok, mensaje}
     DOC_API.marcarSinClase(grupoId, fecha, motivo) · quitarSinClase(grupoId, fecha) → Promise {ok, mensaje}
   ========================================================= */
(function () {
    'use strict';

    var S = window.DOC_SERVIDOR || { hoy: '', grupos: [], registros: {}, notas: {}, rutas: {} };
    var APRUEBA = 3.0;
    var MINIMO  = 80;
    var ESTADOS_ASISTENCIA = ['presente', 'tarde', 'ausente', 'excusa'];

    /* ── Fechas 'AAAA-MM-DD' (hoy es el del servidor: hora de Colombia) ── */
    function pad(n) { return (n < 10 ? '0' : '') + n; }
    function ymd(d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); }
    function parse(s) { var p = s.split('-'); return new Date(+p[0], +p[1] - 1, +p[2]); }
    function masDias(d, n) { var x = new Date(d.getTime()); x.setDate(x.getDate() + n); return x; }
    function diaIso(d) { var w = d.getDay(); return w === 0 ? 7 : w; }
    function minutos(hhmm) { var p = hhmm.split(':'); return +p[0] * 60 + +p[1]; }
    function minAhora() { var a = new Date(); return a.getHours() * 60 + a.getMinutes(); }

    var hoyStr = S.hoy || ymd(new Date());
    var FESTIVOS = S.festivos || {};   // {fecha: nombre} de Colombia (App\Support\Festivos)

    /* ── Lo registrado: asistencia por grupo y fecha, notas por grupo y módulo ── */
    var base = { registros: S.registros || {}, notas: S.notas || {} };

    // Días de clase entre el inicio y el fin del grupo, cada uno con el horario que regía ese día (un cambio de horario
    // no mueve lo ya dictado; AsistenciaService::fechasDictadas y Curso::sesionEn)
    function clasesDe(g) {
        var hist = g.historial || g.horario, out = [];
        for (var d = parse(g.inicio); ymd(d) < g.fin; d = masDias(d, 1)) {
            var f = ymd(d), iso = diaIso(d);
            // Un grupo que ya no tiene: solo las clases de cada vez que lo tuvo (periodos por separado, auditoría general)
            if (g.aCargo && !(g.aCargo.periodos || [[g.aCargo.desde, g.aCargo.hasta]]).some(function (p) { return f >= p[0] && f < p[1]; })) continue;
            var s = hist.find(function (x) { return x.diaIso === iso && (!x.desde || x.desde <= f) && (!x.hasta || x.hasta >= f); });
            if (s) out.push({ fecha: f, dia: s.dia, ini: s.ini, fin: s.fin });
        }
        return out;
    }
    // Ya dictada: antes de hoy, o hoy si la sesión ya terminó
    function dictada(c) { return c.fecha < hoyStr || (c.fecha === hoyStr && minAhora() >= minutos(c.fin)); }

    var grupos = (S.grupos || []).map(function (g) {
        g._clases = clasesDe(g);
        return g;
    });

    /* ── Reglas (las mismas del backend) ── */
    function porcentaje(asistio, falto) { var t = asistio + falto; return t ? Math.round(asistio * 100 / t) : null; }
    function situacion(pct) { return pct === null ? 'sin_datos' : pct >= 90 ? 'bien' : pct >= MINIMO ? 'vigilar' : 'fallas'; }
    function estadoNota(n, h) {
        if (n === null || n === undefined) return 'sin_nota';
        if (n >= APRUEBA) return 'aprobado';
        if (h === null || h === undefined) return 'por_habilitar';
        return h >= APRUEBA ? 'habilito' : 'reprobado';
    }
    // La que cuenta: la de la habilitación si la presentó, si no la nota (Calificacion::notaFinal)
    function notaFinal(n, h) { return h === null || h === undefined ? n : h; }

    function registrosDe(gid, fecha) { return (base.registros[gid] && base.registros[gid][fecha]) || null; }
    function notasDe(gid, mid) { return (base.notas[gid] && base.notas[gid][mid]) || {}; }
    // El módulo pasó (al menos en parte) mientras estaba en el grupo
    function cursoAqui(e, m) {
        var v = e.ventanas || [{ desde: e.desde, hasta: e.hasta }];
        return v.some(function (x) { return x.desde <= m.fin && (!x.hasta || m.ini < x.hasta); });
    }
    // Le toca al docente de este grupo ponerle la nota: activo, o se cambió de grupo después de terminar el módulo aquí
    function pendienteAqui(e, m) {
        return e.matricula.estado === 'activo' || (e.matricula.estado === 'trasladado' && e.hasta && m.fin < e.hasta) || repiteVigente(e, m);
    }
    // Repite aquí este módulo y su repetición todavía se califica (la que cuenta, con la matrícula activa)
    function repiteVigente(e, m) { return e.matricula.estado === 'repite' && !!e.repite && !!e.repite[m.id] && e.repite[m.id].vigente; }
    function estadoRepeticion(r) { return r.nota == null ? 'repite' : (r.nota >= APRUEBA ? 'repitio' : 'reprobado'); }
    // ¿Ese día contaba en el grupo? ventanas = sus pasos por el grupo (Matricula::ventanasEn): un cambio de grupo o un
    // aplazamiento dejan huecos, y nadie va en la lista de una clase de antes de llegar
    function enVentana(e, fecha) {
        var v = e.ventanas || [{ desde: e.desde, hasta: e.hasta }];
        return v.some(function (x) { return fecha >= x.desde && !(x.hasta && fecha >= x.hasta); });
    }

    /* ── Lo que se deriva (se recalcula después de cada guardado) ── */
    function calcular() {
        grupos.forEach(function (g) {
            var sinClase = g.sinClase || {};
            // Un festivo sin asistencia y un día marcado "No hubo clase" no cuentan como clase (Curso::claseEn)
            var hechas = g._clases.filter(function (c) { return dictada(c) && !sinClase[c.fecha] && (!FESTIVOS[c.fecha] || registrosDe(g.id, c.fecha)); });
            g.moduloActual = g.modulos.filter(function (m) { return m.estado === 'en_curso'; })[0] || null;
            g.clases = g._clases.map(function (c) {
                var reg = registrosDe(g.id, c.fecha);
                var estado = sinClase[c.fecha] ? 'sin_clase' : reg ? 'registrada' : FESTIVOS[c.fecha] ? 'festivo'
                    : dictada(c) ? 'sin_registrar' : c.fecha === hoyStr ? 'hoy' : 'futura';
                return { fecha: c.fecha, dia: c.dia, ini: c.ini, fin: c.fin, estado: estado, festivo: FESTIVOS[c.fecha] || null, motivo: sinClase[c.fecha] || null };
            });
            g.sinRegistrar = g.soloConsulta ? [] : g.clases.filter(function (c) { return c.estado === 'sin_registrar'; }).map(function (c) { return c.fecha; });

            var sumA = 0, sumF = 0;
            g.activos = 0; g.graduados = 0; g.bajoMinimo = 0; g.porHabilitar = 0;
            g.estudiantes.forEach(function (e) {
                var a = { P: 0, T: 0, A: 0, E: 0 };
                hechas.forEach(function (c) {
                    if (!enVentana(e, c.fecha)) return;
                    var reg = registrosDe(g.id, c.fecha), x = reg && reg[e.id];
                    if (x) a[{ presente: 'P', tarde: 'T', ausente: 'A', excusa: 'E' }[x.estado]]++;
                });
                a.pct = porcentaje(a.P + a.T, a.A);
                a.situacion = situacion(a.pct);
                e.asistencia = a;

                e.notas = {};
                var finales = [];
                g.modulos.forEach(function (m) {
                    var x = notasDe(g.id, m.id)[e.id];
                    var tiene = x && x.n !== null && x.n !== undefined;
                    var estado;
                    // Con nota (también la que le pusieron en otro grupo: la nota sigue a la matrícula); sin nota, el módulo
                    // que no pasó mientras estaba en este grupo no lo cursó aquí (historial de grupos, NotasRequest)
                    var rep = tiene && x.rep ? x.rep : null, esRep = !!(x && x.esRep);
                    if (tiene) {
                        estado = esRep ? (x.n >= APRUEBA ? 'aprobado' : 'reprobado') : (rep ? estadoRepeticion(rep) : estadoNota(x.n, x.h));
                        // Mientras el módulo no termina la nota es parcial: todavía cambia (Calificacion::estadoEn, 02-12-2026).
                        // Va dentro del if: fuera de él, los else de abajo pisaban la nota de todo módulo terminado (AG1)
                        if (!rep && m.estado !== 'terminado' && g.estado !== 'finalizado' && (x.h === null || x.h === undefined)) estado = 'parcial';
                    } else if (!cursoAqui(e, m)) estado = 'no_cursado';
                    else estado = m.estado === 'por_iniciar' ? 'por_iniciar' : 'sin_nota';
                    var fin = !tiene ? null : (rep && rep.nota != null ? rep.nota : notaFinal(x.n, x.h));
                    e.notas[m.id] = { n: tiene ? x.n : null, h: tiene ? x.h : null, estado: estado, rep: rep, esRep: esRep, final: fin,
                        // Con el Aula en la nota (01-12-2026): nd = la parte del docente, na = el promedio del Aula con que se calculó
                        nd: tiene && x.nd != null ? x.nd : null, na: tiene && x.na != null ? x.na : null,
                        marca: rep && rep.nota != null ? 'R' : (tiene && x.h != null ? 'H' : '') };
                    if (tiene) finales.push(fin);
                    // La habilitación es después de que el módulo termina: uno en curso todavía no cuenta
                    if (estado === 'por_habilitar' && m.estado === 'terminado' && e.matricula.estado === 'activo') g.porHabilitar++;
                });
                e.promedio = finales.length ? Math.round(finales.reduce(function (s, n) { return s + n; }, 0) / finales.length * 10) / 10 : null;

                if (e.matricula.estado === 'activo') g.activos++;
                if (e.matricula.estado === 'graduado') g.graduados++;
                // El % del grupo cuenta a quienes siguen (o terminaron) el programa, no a aplazados ni retirados
                if (e.matricula.estado === 'activo' || e.matricula.estado === 'graduado') {
                    sumA += a.P + a.T; sumF += a.A;
                    if (a.situacion === 'fallas') g.bajoMinimo++;
                }
            });
            g.pct = porcentaje(sumA, sumF);

            // Módulos ya terminados en los que a algún estudiante activo le falta la nota
            g.modulosSinNota = g.soloConsulta ? [] : g.modulos.filter(function (m) { return m.estado === 'terminado'; }).map(function (m) {
                var faltan = g.estudiantes.filter(function (e) { return pendienteAqui(e, m) && e.notas[m.id].estado === 'sin_nota'; }).length;
                return { modulo: m, faltan: faltan };
            }).filter(function (x) { return x.faltan > 0; });
        });
    }
    calcular();

    function planilla(g, fecha) {
        return g.estudiantes.filter(function (e) { return enVentana(e, fecha); });
    }

    /* ── Envío al servidor ── */
    var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';

    function enviar(url, cuerpo) {
        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify(cuerpo)
        }).then(function (r) {
            return r.json().catch(function () { return {}; }).then(function (j) {
                if (r.ok) return j;
                var msg;
                if (r.status === 422 && j.errors) msg = j.errors[Object.keys(j.errors)[0]][0];
                else if (r.status === 401) msg = 'Tu sesión se cerró. Vuelve a ingresar para guardar.';
                else if (r.status === 419) msg = 'La página estuvo abierta mucho tiempo. Recárgala y vuelve a guardar.';
                else if (r.status === 403) msg = j.message || 'Ese grupo no es tuyo.';
                throw new Error(msg || 'No se pudo guardar. Intenta de nuevo.');
            });
        }, function () {
            throw new Error('No hay conexión con el servidor. Revisa tu internet e intenta de nuevo.');
        });
    }
    /* El Aula virtual en la nota del módulo (01-12-2026): promedio de lo que cuenta (lo no hecho y cerrado vale 1,0) y la
       nota del módulo = Aula × peso + docente × el resto (CursoModuloPeso::nota) */
    // En décimas enteras y mitad hacia arriba, igual que CursoModuloPeso (con flotantes, 1,55 daba 1,6 en el servidor y
    // 1,5 aquí, y una nota podía aprobar allá y perder aquí: AG15)
    function decimas(n) { return Math.round(n * 10); }
    function promedioNotas(notas) {
        if (!notas.length) return null;
        var s = notas.reduce(function (t, n) { return t + decimas(n); }, 0);
        return Math.floor((2 * s + notas.length) / (2 * notas.length)) / 10;
    }
    function promedioAula(gid, estId, modId) {
        var A = S.aula || {}, l = ((A[gid] || {})[estId] || {})[modId] || [];
        return promedioNotas(l.map(function (x) { return x.nota; }));
    }
    function notaModulo(docente, aula, peso) {
        if (docente === null || docente === undefined) return null;
        return aula === null || !peso ? docente : Math.floor((decimas(aula) * peso + decimas(docente) * (100 - peso) + 50) / 100) / 10;
    }
    function ruta(plantilla, valores) {
        return plantilla.replace(/__(\w+)__/g, function (_, k) { return encodeURIComponent(valores[k]); });
    }

    window.DOC_DATOS = {
        hoy: hoyStr,
        grupos: grupos,
        APRUEBA: APRUEBA,
        MINIMO: MINIMO,
        ESTADOS_ASISTENCIA: ESTADOS_ASISTENCIA,
        planilla: planilla,
        registros: registrosDe,
        estadoNota: estadoNota,
        notaFinal: notaFinal, repiteVigente: repiteVigente, promedioAula: promedioAula, notaModulo: notaModulo, promedioNotas: promedioNotas,
        porcentaje: porcentaje,
        situacion: situacion
    };

    window.DOC_API = {
        /* registros: { estudianteId: {estado: 'presente'|'tarde'|'ausente'|'excusa', motivo} } */
        guardarAsistencia: function (grupoId, fecha, registros) {
            return enviar(ruta(S.rutas.asistencia, { GRUPO: grupoId }), { fecha: fecha, registros: registros }).then(function (r) {
                var limpio = {};
                Object.keys(registros).forEach(function (id) {
                    var x = registros[id];
                    limpio[id] = { estado: x.estado, motivo: x.estado === 'excusa' ? String(x.motivo || '').trim() : null };
                });
                base.registros[grupoId] = base.registros[grupoId] || {};
                base.registros[grupoId][fecha] = limpio;
                calcular();
                return r;
            });
        },

        /* "No hubo clase" ese día (con el motivo) y deshacerlo */
        marcarSinClase: function (grupoId, fecha, motivo) {
            return enviar(ruta(S.rutas.sinClase, { GRUPO: grupoId }), { fecha: fecha, motivo: motivo }).then(function (r) {
                var g = grupos.filter(function (x) { return x.id === grupoId; })[0];
                if (g) { g.sinClase = g.sinClase || {}; g.sinClase[fecha] = String(motivo).trim(); }
                calcular();
                return r;
            });
        },
        quitarSinClase: function (grupoId, fecha) {
            return enviar(ruta(S.rutas.conClase, { GRUPO: grupoId }), { fecha: fecha }).then(function (r) {
                var g = grupos.filter(function (x) { return x.id === grupoId; })[0];
                if (g && g.sinClase) delete g.sinClase[fecha];
                calcular();
                return r;
            });
        },

        /* notas: { estudianteId: {n: número|null, h: número|null} } — solo las que cambiaron */
        guardarNotas: function (grupoId, moduloId, notas) {
            return enviar(ruta(S.rutas.notas, { GRUPO: grupoId, MODULO: moduloId }), { notas: notas }).then(function (r) {
                base.notas[grupoId] = base.notas[grupoId] || {};
                // Las notas del módulo como quedaron guardadas (con el Aula, la del módulo la calcula el servidor)
                base.notas[grupoId][moduloId] = (r && r.notas) || {};
                calcular();
                return r;
            });
        },

        /* Cuánto vale el Aula en la nota del módulo: 0, 10, 20, 30, 40 o 50 (01-12-2026) */
        cambiarPeso: function (grupoId, moduloId, peso) {
            return enviar(ruta(S.rutas.peso, { GRUPO: grupoId, MODULO: moduloId }), { peso: peso, _method: 'PATCH' }).then(function (r) {
                var g = grupos.filter(function (x) { return x.id === grupoId; })[0];
                var m = g && g.modulos.filter(function (x) { return x.id === moduloId; })[0];
                if (m) m.pesoAula = peso;
                base.notas[grupoId] = base.notas[grupoId] || {};
                base.notas[grupoId][moduloId] = (r && r.notas) || {};
                calcular();
                return r;
            });
        }
    };
})();
