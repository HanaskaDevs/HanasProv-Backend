<?php
// Agregar estas líneas dentro de routes/api.php (o incluir así):

require app_path('Modules/Auth/routes.php');
require app_path('Modules/Proveedores/routes.php');
require base_path('app/Modules/Documentos_Proveedor/routes.php');
require base_path('app/Modules/Ficha_Productos/routes.php');
require base_path('app/Modules/Empresas/routes.php');
require base_path('app/Modules/Pedidos/routes.php');
require base_path('app/Modules/Reclamos/routes.php');
require base_path('app/Modules/Asistente/routes.php');
require base_path('app/Modules/Configuraciones/routes.php');
require base_path('app/Modules/Responsables/routes.php');
require base_path('app/Modules/Auditorias/routes.php');
require base_path('app/Modules/Catalogos/routes.php');
require base_path('app/Modules/Catalogo_Productos/routes.php');
require base_path('app/Modules/Horarios_Entrega/routes.php');
require base_path('app/Modules/Legal/routes.php');
require base_path('app/Modules/Facturas/routes.php');
require base_path('app/Modules/Centro_Aprobacion/routes.php');
require base_path('app/Modules/Noticias/routes.php');
