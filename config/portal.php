<?php

/*
|--------------------------------------------------------------------------
| Datos del portal que son de NEGOCIO, no de infraestructura
|--------------------------------------------------------------------------
|
| Van en un config y no incrustados en un service porque son datos que
| cambian por decisión de la empresa (se va una persona, cambia un correo)
| y no debería hacer falta tocar código ni desplegar para eso.
|
| Los consume el asistente (Hana) para poder decirle a un proveedor a quién
| escribirle, y el footer para la información de contacto.
|
*/

return [

    /*
    | CORREOS MASIVOS
    |
    | segundos_entre_envios: cuánto se espacia cada correo cuando salen
    | muchos de una vez (carga masiva por Excel y reenvío masivo de
    | códigos de activación).
    |
    | POR QUÉ: el servidor de correo de Hanaska limita el volumen. Cuando
    | salen decenas de golpe responde "450 4.7.1 too much mail from ..." y
    | esos avisos terminan en failed_jobs: el proveedor nunca recibe su
    | código aunque la pantalla haya dicho que todo salió bien. Ya pasó (14
    | rechazos registrados en septiembre). Espaciándolos, el servidor los
    | acepta.
    |
    | Con 5 segundos, 60 proveedores tardan 5 minutos en salir. Si el
    | servidor sigue rechazando, se sube; si un día se cambia de servidor
    | de correo y deja de frenar, se baja a 0.
    */
    'correos' => [
        'segundos_entre_envios' => (int) env('CORREO_SEGUNDOS_ENTRE_ENVIOS', 5),
    ],

    /*
    | PEDIDOS DE COMPRA
    |
    | dias_ventana: cuántos días hacia atrás mira la sincronización sobre
    | Fecha_Registro_BC. Es la RED DE SEGURIDAD del proceso, no un ajuste
    | de rendimiento: un pedido que queda fuera de esta ventana no lo trae
    | nadie, ni el cron ni el botón del proveedor. Con 4 corridas diarias y
    | 7 días, el portal se recupera solo de una semana entera caída.
    |
    | Se puede subir sin miedo: los pedidos ya importados se descartan con
    | un NOT EXISTS contra el índice de Pedido_Compra, así que ampliar la
    | ventana no multiplica el trabajo, solo el barrido sobre las tablas
    | de BC.
    */
    'pedidos' => [
        'dias_ventana' => (int) env('PEDIDOS_DIAS_VENTANA', 7),
    ],

    /*
    | A quién derivar según el tipo de problema. Hana usa esto cuando el
    | usuario pide hablar con alguien; sin esta lista el modelo inventaría
    | una dirección de correo, que es exactamente lo que no queremos.
    */
    'contactos' => [
        'administracion' => [
            'etiqueta' => 'Administración',
            'email' => env('PORTAL_CONTACTO_ADMIN', 'mlopez@hanaska.com'),
            'para' => 'dudas sobre la calificación, aprobaciones, reclamos y temas comerciales',
        ],
        'sistemas' => [
            'etiqueta' => 'Sistemas',
            'emails' => array_filter(explode(',', (string) env(
                'PORTAL_CONTACTO_SISTEMAS',
                'iflores@hanaska.com,amanito@hanaska.com'
            ))),
            'para' => 'problemas técnicos: no puede entrar, un archivo no sube, algo del portal falla',
        ],
    ],

    /*
    | Delegado de Protección de Datos Personales. Es el destinatario del
    | formulario de atención de derechos y el contacto que se publica en la
    | política. La LOPDP exige que este canal exista y esté disponible.
    */
    /*
    | Feriados que NO se pueden derivar del calendario: los puentes que el
    | Ejecutivo traslada por decreto cada año (Ley de Optimización de
    | Feriados) y los feriados locales del cantón.
    |
    | Los nacionales fijos y los que dependen de Pascua (Viernes Santo y
    | Carnaval) ya los calcula App\Shared\FeriadosEcuador: acá van SOLO los
    | agregados. Formato Y-m-d.
    */
    'feriados_adicionales' => array_filter(
        explode(',', (string) env('PORTAL_FERIADOS_ADICIONALES', ''))
    ),

    /*
    | A quién se le escala cuando un proveedor entregó y pasó una hora sin
    | que nadie registre la calificación de esa recepción. Ver
    | AvisarRecepcionesSinCalificarCommand.
    |
    | Va en configuración y no en el comando porque es una lista de personas:
    | cambia cuando alguien entra o sale del equipo, y eso no debería
    | necesitar un despliegue.
    */
    'alertas_recepcion_sin_calificar' => array_filter(array_map('trim', explode(',', (string) env(
        'PORTAL_ALERTAS_RECEPCION',
        'apadilla@hanaska.com,vacurio@hanaska.com,amanito@hanaska.com'
    )))),

    /*
    | Correos que SIEMPRE reciben el aviso de "hay productos esperando a
    | Compras", además de los usuarios con rol Compras de esa empresa.
    |
    | Son las jefaturas (pedido explícito del usuario, 23-sep-2026): no
    | tienen el rol Compras en el portal, pero quieren enterarse igual.
    | Van en configuración y no escritas en el service porque es una lista
    | de personas: cambia cuando alguien entra o sale del puesto, y eso no
    | debería necesitar un despliegue.
    */
    'copias_aviso_compras' => array_filter(array_map('trim', explode(',', (string) env(
        'PORTAL_COPIAS_AVISO_COMPRAS',
        'mlopez@hanaska.com,mpruna@hanaska.com'
    )))),

    /*
    | Cuánto se espera, después de marcada la entrega, antes de escalar.
    */
    'horas_para_alertar_recepcion' => (int) env('PORTAL_HORAS_ALERTA_RECEPCION', 1),

    /*
    | Techo general de peticiones por minuto de la API (ver
    | AppServiceProvider::registrarLimitesDePeticiones).
    |
    | Van en config y no escritos en el código porque el valor correcto
    | depende de cuánta gente use el portal y desde cuántas redes, y eso
    | cambia sin que cambie el código.
    |
    | Referencia para calibrarlos: la pantalla más pesada (Modo TV) hace 4
    | peticiones cada 20 s = 12 por minuto. Un usuario normal navegando
    | rara vez pasa de 30.
    */
    'limite_peticiones_autenticado' => (int) env('LIMITE_PETICIONES_AUTENTICADO', 120),
    'limite_peticiones_anonimo' => (int) env('LIMITE_PETICIONES_ANONIMO', 300),

    /*
    | Bloqueo de IP por barrido de correos inexistentes (ver
    | AuthService::evaluarBloqueoDeIp).
    |
    | 'excluidas': IPs que NUNCA se bloquean. Por defecto el proxy TLS de
    | redes (10.100.60.6): hoy TODO el tráfico del portal llega con esa IP,
    | porque el proxy no le pasa a Laravel la IP real del cliente. Bloquearla
    | dejaba afuera a todos los usuarios de todas las redes (pasó el
    | 10-oct-2026: un proveedor escribió mal su correo 5 veces y el portal
    | quedó cerrado dos días). Mientras el proxy no mande X-Forwarded-For,
    | contra el barrido protegen el captcha, el límite de peticiones y el
    | bloqueo por cuenta.
    |
    | 'minutos': el bloqueo caduca solo. Antes era permanente y solo
    | Sistemas podía levantarlo, pero si la IP bloqueada es la de Sistemas
    | nadie puede entrar a levantarlo.
    */
    'bloqueo_ip' => [
        'intentos' => (int) env('BLOQUEO_IP_INTENTOS', 10),
        'minutos' => (int) env('BLOQUEO_IP_MINUTOS', 30),
        'excluidas' => array_values(array_filter(array_map('trim', explode(',', (string) env('BLOQUEO_IP_EXCLUIDAS', '10.100.60.6'))))),
    ],

    /*
    | Cuánto vale un código de un solo uso, en minutos.
    |
    | SON DOS PLAZOS DISTINTOS A PROPÓSITO, aunque el correo y la pantalla
    | se parezcan:
    |
    | - ACTIVACIÓN ('Bienvenida'): 3 días. Es el código que estrena la
    |   cuenta de un proveedor. Se le manda a alguien que NO está esperando
    |   el correo: puede llegarle un viernes a la tarde, caer en no
    |   deseados, o simplemente no revisar el buzón hasta el lunes. Con 20
    |   minutos, prácticamente todos vencían sin usarse y había que
    |   reenviarlos a mano uno por uno. Con la carga masiva eso se
    |   multiplica por la cantidad de filas del Excel.
    |
    | - RESTABLECER CONTRASEÑA ('Reset'): 20 minutos, como siempre. Acá SÍ
    |   hay alguien esperando el correo (acaba de pedirlo), así que un plazo
    |   corto no molesta a nadie. Y el riesgo es otro: ese código deja
    |   cambiar la contraseña de una cuenta que YA está en uso. Un código de
    |   reset vivo tres días en una bandeja es una ventana de tres días para
    |   que alguien con acceso a ese correo se quede con la cuenta.
    |
    | Si se cambian estos valores hay que actualizar también el texto de la
    | Política de Protección de Datos del frontend, que declara la vigencia.
    */
    'vigencia_codigo_activacion_minutos' => (int) env('PORTAL_VIGENCIA_CODIGO_ACTIVACION_MINUTOS', 4320),
    'vigencia_codigo_reset_minutos' => (int) env('PORTAL_VIGENCIA_CODIGO_RESET_MINUTOS', 20),

    /*
    | Desde cuándo la suspensión automática por documentación vencida
    | empieza a aplicarse de verdad.
    |
    | Decisión del negocio (2-sep-2026): hasta el 31 de diciembre de 2026 el
    | portal AVISA de los documentos vencidos pero NO suspende ni inactiva a
    | nadie -> los proveedores están terminando de cargar su documentación y
    | bloquearlos ahora los dejaría afuera por algo que todavía están
    | resolviendo. A partir del 1 de enero de 2027 el ciclo funciona
    | completo, como estaba pensado.
    |
    | Va como FECHA y no como un interruptor que alguien tiene que acordarse
    | de prender: el cambio ocurre solo el día que corresponde. El
    | interruptor manual de Configuraciones sigue existiendo y es
    | independiente -> para suspender hacen falta las dos cosas (que la
    | fecha haya llegado Y que el interruptor esté encendido).
    |
    | Los AVISOS por correo no pasan por acá: siguen saliendo igual todo
    | 2026 (ver AvisarVencimientoDocumentosCommand).
    */
    'suspension_documentos_desde' => env('SUSPENSION_DOCUMENTOS_DESDE', '2027-01-01'),

    /*
    | Desde cuándo la calificación de recepciones exige la documentación al
    | día (pedido del usuario, 26-oct-2026). En 2026 a un proveedor que no
    | subió sus documentos obligatorios, o que los tiene vencidos, igual se
    | le califica la recepción: la pantalla solo lo marca. Desde esta fecha
    | ya no se puede empezar una calificación hasta que se ponga al día.
    | Misma idea que la suspensión de arriba: va como FECHA para que el
    | cambio ocurra solo.
    */
    'recepciones_exigen_documentos_desde' => env('RECEPCIONES_EXIGEN_DOCUMENTOS_DESDE', '2027-01-01'),

    /*
    | Recordatorio de registro incompleto (pedido del usuario, 29-oct-2026;
    | ampliado el 22-dic-2026). Desde que el proveedor se registra, cada
    | estos días le llega un correo con lo que le falta: la ficha, si no la
    | terminó, y los documentos obligatorios sin subir. Deja de llegar cuando
    | no le falta nada (ver RecordatorioDocumentacionService). Antes del
    | 22-dic eran 7 días y solo documentos.
    */
    'dias_recordatorio_documentacion' => (int) env('PORTAL_DIAS_RECORDATORIO_DOCUMENTACION', 3),

    'proteccion_datos' => [
        'email' => env('PORTAL_EMAIL_PROTECCION_DATOS', 'protecciondedatos@hanaska.com'),
    ],

    /*
    | Flujo de arribo del calendario de horarios de entrega (ver
    | HorarioEntregaService). Si el Guardia no marca "arribó" dentro de
    | 'minutos_atrasado_a_rechazado' desde la Hora_Llegada programada, el
    | horario pasa solo a Rechazado y el Guardia ya no puede marcar arribo
    | directo: solo puede mandar una Solicitud_Aprobacion_Arribo, que la
    | resuelve Bodega (ver 'aprobacion_arribo' abajo).
    */
    /*
    | Quién aprueba los arribos tardíos (18-dic-2026, pedido del usuario: ya
    | no Valeria Acurio sino Bodega, según la clasificación del turno):
    |   - Perecibles: sparrales@hanaska.com
    |   - No perecibles y Fruver: wnacimba@hanaska.com
    | Si el camión trae turnos de varias clasificaciones (turnos seguidos),
    | la solicitud les llega a todos los que correspondan y vale la primera
    | respuesta. Cada aprobador puede delegar sus aprobaciones por días a un
    | supervisor (tabla Delegacion_Aprobacion_Arribo).
    |
    | Estos valores son SOLO el punto de partida: Sistemas los cambia desde el
    | portal (Aprobaciones de arribo -> Quién aprueba), que los guarda en
    | Configuracion y manda sobre lo de acá. Ver AprobadoresArriboService.
    | 'supervisores': correos separados por coma (los que pueden recibir una
    | delegación, además de los otros aprobadores).
    */
    'aprobacion_arribo' => [
        'aprobadores' => [
            'Perecibles' => env('PORTAL_ARRIBO_APROBADOR_PERECIBLES', 'sparrales@hanaska.com'),
            'No_Perecibles' => env('PORTAL_ARRIBO_APROBADOR_NO_PERECIBLES', 'wnacimba@hanaska.com'),
            'Fruver' => env('PORTAL_ARRIBO_APROBADOR_FRUVER', 'wnacimba@hanaska.com'),
        ],
        'supervisores' => env('PORTAL_ARRIBO_SUPERVISORES', ''),
        // Tope de una delegación: es para un día libre o unas vacaciones.
        'max_dias_delegacion' => (int) env('PORTAL_ARRIBO_MAX_DIAS_DELEGACION', 31),
    ],

    'minutos_atrasado_a_rechazado' => (int) env('PORTAL_MINUTOS_ATRASADO_A_RECHAZADO', 30),

    // Margen de puntualidad (03-dic-2026, pedido del usuario): hasta estos
    // minutos completos después de la cita todavía es "A tiempo" (cita 10:00:
    // 10:07 y 10:10:59 a tiempo; 10:11 atrasado). Ver
    // HorarioEntregaProveedor::llegaPuntual. No cambia el Rechazado (30 min).
    'minutos_gracia_puntualidad' => (int) env('PORTAL_MINUTOS_GRACIA_PUNTUALIDAD', 10),

    // Turnos seguidos (03-dic-2026, ver TurnosSeguidos): dos turnos del mismo
    // proveedor el mismo día cuyas horas de llegada están a estos minutos o
    // menos son un solo bloque (un arribo para los dos, y el Rechazado se
    // cuenta desde el último). Con 0 solo se juntan turnos a la misma hora.
    'minutos_turnos_seguidos' => (int) env('PORTAL_MINUTOS_TURNOS_SEGUIDOS', 60),

    /*
    | El calendario de horarios de entrega se administra SOLO desde Business
    | Central (decisión del usuario, 10-nov-2026; extensión
    | Calendario_Portal_Proveedores). Con esto en true la pantalla del portal
    | no puede crear, editar, dar de baja ni cargar por Excel: lo que se
    | cambiara aquí lo pisaría la siguiente sincronización de BC. La
    | integración con BC (/api/integraciones/bc/...) NO se ve afectada.
    | Para volver a editar desde el portal: PORTAL_HORARIOS_SOLO_BC=false en
    | el .env + config:clear (el frontend tiene además los botones ocultos).
    */
    'horarios_solo_bc' => (bool) env('PORTAL_HORARIOS_SOLO_BC', true),

    /*
    | Pedidos fuera de planificación (19-nov-2026, pedido del usuario; ver
    | FueraPlanificacionService). Turnos sueltos que Compras agenda en
    | Business Central dentro de estas ventanas. La semana va de sábado 01:00 a
    | sábado 01:00: a esa hora BC borra los de la semana anterior (en la base
    | del portal quedan como historial).
    |
    | - Un solo turno a la vez por CLASIFICACIÓN (sin importar la bodega ni el
    |   andén) y solo entre turnos fuera de planificación: el calendario
    |   semanal no cuenta (decisiones del usuario).
    | - Duración 15, 30, 45 o 60 min (desde el 04-dic-2026, pedido del
    |   usuario: muchas recepciones toman menos; antes 20, 40 o 60), y el
    |   turno tiene que TERMINAR a la hora de cierre o antes: si cierra a las
    |   16:00, a las 15:50 no cabe uno de 15.
    |   'duraciones_anteriores' (20 y 40) se siguen aceptando SOLO para que
    |   los turnos ya agendados con esas duraciones, que BC vuelve a mandar
    |   en cada sincronización, no salgan con error. No se ofrecen.
    | - El Guardia puede marcar el arribo hasta 'tolerancia_minutos' después
    |   de la hora del turno (10, inclusive). Pasado eso no se registra y no
    |   hay solicitud de aprobación (decisión del usuario: bloqueo total).
    |
    | LAS MISMAS VENTANAS ESTÁN EN BUSINESS CENTRAL (codeunit "CPP Fuera
    | Plan" de la extensión Calendario_Portal_Proveedores), que valida al
    | escribir. Si cambian, hay que cambiarlas en los dos lados; el portal es
    | el que manda (vuelve a validar todo lo que llega).
    */
    'fuera_planificacion' => [
        'tolerancia_minutos' => (int) env('PORTAL_FUERA_PLANIFICACION_TOLERANCIA_MIN', 10),
        'duraciones' => [15, 30, 45, 60],
        'duraciones_anteriores' => [20, 40],
        // Clasificación => día => [apertura, cierre] en 'HH:MM'.
        'ventanas' => [
            'Perecibles' => [
                'Jueves' => ['15:00', '17:00'],
                'Viernes' => ['09:00', '12:00'],
            ],
            'No_Perecibles' => [
                'Jueves' => ['15:20', '17:00'],
                'Viernes' => ['09:00', '16:00'],
            ],
            'Fruver' => [
                'Lunes' => ['14:00', '15:00'],
                'Martes' => ['14:00', '15:00'],
                'Miercoles' => ['14:00', '15:00'],
                'Jueves' => ['14:00', '15:00'],
                'Sabado' => ['15:00', '16:00'],
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Facturas del proveedor (15-dic-2026)
    |--------------------------------------------------------------------------
    |
    | El proveedor consulta sus facturas y notas de crédito, pendientes de
    | pago y ya pagadas. Se leen EN VIVO de Business Central (movimientos de
    | proveedor, config bc.servicios.movs_proveedor): una copia que se
    | atrasara le mostraría "pendiente" una factura que ya se pagó, que es
    | justo la llamada que este módulo quiere evitar.
    |
    | - 'cache_minutos': cuánto vale una respuesta de BC antes de volver a
    |   pedirla. Evita una consulta a BC por cada clic.
    | - 'respaldo_horas': si BC no responde, se muestra la última respuesta
    |   buena (avisando de cuándo es) durante este tiempo, en vez de un error.
    | - 'dias_pagadas': rango por defecto de la pestaña de pagadas.
    | - 'max_dias_rango': rango máximo que se le deja pedir (BC tarda unos
    |   7 ms por fila: un proveedor grande son ~1000 documentos al año).
    | - 'exigir_verificacion': el RUC de la ficha lo escribe el propio
    |   proveedor, así que NO alcanza para mostrar cuentas por pagar: con
    |   esto en true, además se exige que el correo de la cuenta (el que
    |   Hanaska invitó) coincida con un correo de su ficha de proveedor en
    |   BC, o su dominio propio, o que el proveedor ya esté Aprobado. Ver
    |   FacturasProveedorService::estaVerificado().
    */
    'facturas' => [
        'habilitado' => (bool) env('PORTAL_FACTURAS_HABILITADO', true),
        'cache_minutos' => (int) env('PORTAL_FACTURAS_CACHE_MIN', 10),
        'respaldo_horas' => (int) env('PORTAL_FACTURAS_RESPALDO_HORAS', 12),
        'dias_pagadas' => (int) env('PORTAL_FACTURAS_DIAS_PAGADAS', 90),
        'max_dias_rango' => (int) env('PORTAL_FACTURAS_MAX_DIAS', 366),
        'exigir_verificacion' => (bool) env('PORTAL_FACTURAS_EXIGIR_VERIFICACION', true),
        // Dominios de correo que no identifican a una empresa: coincidir
        // en "gmail.com" no demuestra nada.
        'dominios_genericos' => [
            'gmail.com', 'hotmail.com', 'hotmail.es', 'outlook.com', 'outlook.es', 'live.com',
            'yahoo.com', 'yahoo.es', 'icloud.com', 'msn.com', 'aol.com', 'protonmail.com',
            'andinanet.net', 'uio.satnet.net', 'cablemodem.com.ec', 'puntonet.ec', 'tvcable.net.ec',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Centro de aprobación (15-dic-2026)
    |--------------------------------------------------------------------------
    |
    | La bandeja única de quien califica: fichas, documentos y productos de
    | todos los proveedores en una sola cola, ordenada por antigüedad y por
    | cuánto le falta a cada proveedor para quedar aprobado.
    |
    | max_por_lote: cuántos documentos o productos se aprueban de una vez.
    |   Cada aprobación corre las mismas reglas que la pantalla de siempre
    |   (y puede terminar aprobando al proveedor, con su correo), así que un
    |   lote enorme dejaría la petición esperando.
    |
    | LECTURA ASISTIDA (apagada por defecto). Hana lee el PDF y le dice a
    | quien revisa qué documento es, a nombre de quién está, qué fechas trae
    | y si ve algo raro. NUNCA decide: aprobar o rechazar lo hace la persona.
    | Encenderla significa dos cosas que tiene que decidir la empresa:
    |   1. El PDF del proveedor se envía al mismo servicio de IA que ya usa
    |      Hana (ANTHROPIC_API_KEY).
    |   2. Cada lectura cuesta (centavos por documento). Tiene SU PROPIO tope
    |      mensual, aparte del de Hana, para que leer documentos nunca deje
    |      al chat sin presupuesto ni al revés.
    | Cada documento se lee una sola vez: el resultado se guarda dias_cache
    | días y lo ven todos los que revisan.
    */
    'centro_aprobacion' => [
        'max_por_lote' => (int) env('PORTAL_CENTRO_APROBACION_MAX_LOTE', 100),
        'lectura' => [
            'habilitada' => (bool) env('PORTAL_LECTURA_ASISTIDA_HABILITADA', false),
            'limite_mensual_usd' => (float) env('PORTAL_LECTURA_ASISTIDA_LIMITE_MENSUAL_USD', 10),
            // low alcanza para leer y comparar datos; más esfuerzo = más costo.
            'esfuerzo' => env('PORTAL_LECTURA_ASISTIDA_ESFUERZO', 'low'),
            'max_tokens' => (int) env('PORTAL_LECTURA_ASISTIDA_MAX_TOKENS', 4000),
            'max_mb' => (int) env('PORTAL_LECTURA_ASISTIDA_MAX_MB', 8),
            'segundos_espera' => (int) env('PORTAL_LECTURA_ASISTIDA_SEGUNDOS', 50),
            'dias_cache' => (int) env('PORTAL_LECTURA_ASISTIDA_DIAS_CACHE', 90),
        ],
    ],

];
