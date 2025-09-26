<?php
require_once 'config/config.php';
require_once 'includes/auth.php';
require_once 'includes/helpers.php';

$menuItems = getMenuItems();
$traditionalItems = array_filter($menuItems, fn($item) => $item['category'] === 'traditional');
$specialItems = array_filter($menuItems, fn($item) => $item['category'] === 'special');
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Buñuelos - Sistema de Pedidos</title>
    
    <!-- Base CSS -->
    <link rel="stylesheet" href="public/css/app.css">
    
    <!-- Panel-specific CSS -->
    <link rel="stylesheet" href="public/css/panels/order-type.css">
    <link rel="stylesheet" href="public/css/panels/customer-info.css">
    <link rel="stylesheet" href="public/css/panels/menu.css">
    <link rel="stylesheet" href="public/css/panels/delivery.css">
    <link rel="stylesheet" href="public/css/panels/summary.css">
    
    <style>
        /* Footer Banner Minimalista */
        .footer-banner {
            position: fixed;
            bottom: 0;
            left: 0;
            right: 0;
            background: #2b2a2aff;
            color: #fdfcfcff;
            padding: 15px 20px;
            font-size: 13px;
            text-align: center;
            z-index: 1000;
            border-top: 1px solid #333;
        }

        .footer-content {
            max-width: 1200px;
            margin: 0 auto;
            line-height: 1.4;
        }

        .footer-text {
            margin-bottom: 5px;
        }

        .footer-link {
            color: #ff6b35;
            text-decoration: none;
            transition: color 0.3s ease;
        }

        .footer-link:hover {
            color: #ff8c5a;
            text-decoration: underline;
        }

        .highlight {
            color: #ff6b35;
        }

        /* Adjust body padding to prevent content overlap */
        body {
            padding-bottom: 70px !important;
        }

        /* Responsive Design */
        @media (max-width: 768px) {
            .footer-banner {
                padding: 12px 15px;
                font-size: 12px;
            }
            
            .footer-text {
                margin-bottom: 3px;
            }
        }

        @media (max-width: 480px) {
            .footer-banner {
                font-size: 11px;
                padding: 10px;
            }
        }
    </style>
    
</head>

<body>
    <div id="app">
        <!-- SISTEMA DE ESTADO CENTRALIZADO -->
        <script>
        // Crear sistema de estado global robusto
        (function() {
            'use strict';
            
            // Definir el estado global de la aplicación
            const AppState = {
                // Datos del pedido
                customerName: '',
                orderType: '',
                quantities: {},
                deliveryData: null,
                orderCode: '',
                currentView: 'orderTypeView',
                
                // Método de navegación básico
                showView: function(viewId) {
                    console.log('🔄 Navegando a vista:', viewId);
                    
                    // Verificar que la vista existe
                    const targetView = document.getElementById(viewId);
                    if (!targetView) {
                        console.error('❌ Vista no encontrada:', viewId);
                        return false;
                    }
                    
                    // Ocultar todas las vistas
                    document.querySelectorAll('.view').forEach(view => {
                        view.style.display = 'none';
                    });
                    
                    // Mostrar vista objetivo
                    targetView.style.display = 'block';
                    this.currentView = viewId;
                    
                    // Disparar evento personalizado
                    window.dispatchEvent(new CustomEvent('viewChanged', {
                        detail: { viewId: viewId }
                    }));
                    
                    console.log('✅ Vista cambiada exitosamente:', viewId);
                    return true;
                },
                
                // Validación de estado
                validate: function() {
                    const errors = [];
                    
                    if (!this.customerName?.trim()) {
                        errors.push('Nombre del cliente requerido');
                    }
                    
                    if (!this.orderType) {
                        errors.push('Tipo de pedido requerido');
                    }
                    
                    if (!this.quantities || Object.keys(this.quantities).length === 0) {
                        errors.push('Debe seleccionar al menos un producto');
                    }
                    
                    if (this.orderType === 'delivery' && !this.deliveryData) {
                        errors.push('Datos de entrega requeridos');
                    }
                    
                    return errors;
                },
                
                // Resetear estado
                reset: function() {
                    this.customerName = '';
                    this.orderType = '';
                    this.quantities = {};
                    this.deliveryData = null;
                    this.orderCode = '';
                    this.currentView = 'orderTypeView';
                    console.log('🔄 Estado de la aplicación reseteado');
                },
                
                // Obtener resumen del pedido
                getOrderSummary: function() {
                    const menuItems = window.menuItems || [];
                    const selectedItems = menuItems.filter(item => this.quantities[item.id] > 0)
                                                  .map(item => ({
                                                      ...item,
                                                      quantity: this.quantities[item.id],
                                                      subtotal: item.price * this.quantities[item.id]
                                                  }));
                    
                    const subtotal = selectedItems.reduce((sum, item) => sum + item.subtotal, 0);
                    const deliveryFee = this.orderType === 'delivery' ? 2000 : 0;
                    const total = subtotal + deliveryFee;
                    
                    return {
                        items: selectedItems,
                        subtotal: subtotal,
                        deliveryFee: deliveryFee,
                        total: total
                    };
                }
            };
            
            // Hacer AppState disponible globalmente de forma segura
            window.appState = AppState;
            
            // Crear getter/setter para app para compatibilidad
            Object.defineProperty(window, 'app', {
                get: function() { 
                    return window.appState; 
                },
                set: function(value) { 
                    console.warn('⚠️ Intento de sobrescribir app object detectado y bloqueado');
                },
                configurable: false,
                enumerable: true
            });
            
            // Sistema de vigilancia de vistas mejorado
            let viewWatcherInterval = null;
            
            function startViewWatcher() {
                if (viewWatcherInterval) clearInterval(viewWatcherInterval);
                
                viewWatcherInterval = setInterval(() => {
                    const views = document.querySelectorAll('.view');
                    const visibleViews = Array.from(views).filter(view => 
                        view.style.display === 'block' || 
                        (view.style.display === '' && !view.hidden)
                    );
                    
                    if (visibleViews.length > 1) {
                        console.warn('⚠️ Múltiples vistas visibles detectadas, corrigiendo...');
                        
                        // Mantener solo la última vista que debería estar visible
                        const currentView = document.getElementById(AppState.currentView);
                        
                        views.forEach(view => {
                            if (view !== currentView) {
                                view.style.display = 'none';
                            }
                        });
                        
                        if (currentView) {
                            currentView.style.display = 'block';
                        }
                    }
                }, 100);
            }
            
            // Inicializar cuando el DOM esté listo
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', () => {
                    startViewWatcher();
                    AppState.showView('orderTypeView');
                    console.log('✅ Sistema de estado centralizado inicializado');
                });
            } else {
                startViewWatcher();
                AppState.showView('orderTypeView');
                console.log('✅ Sistema de estado centralizado inicializado');
            }
            
            // Limpiar al salir
            window.addEventListener('beforeunload', () => {
                if (viewWatcherInterval) {
                    clearInterval(viewWatcherInterval);
                }
            });
            
        })();
        </script>

        <!-- Include all panels -->
        <?php include 'views/panels/order-type-panel.php'; ?>
        <?php include 'views/panels/customer-info-panel.php'; ?>
        <?php include 'views/panels/menu-panel.php'; ?>
        <?php include 'views/panels/delivery-panel.php'; ?>
        <?php include 'views/panels/summary-panel.php'; ?>
    </div>

    <!-- FOOTER BANNER -->
    <footer class="footer-banner">
        <div class="footer-content">
            <div class="footer-text">
                © 2025 El Rey de los Buñuelos. Todos los derechos reservados.
            </div>
            <div class="footer-text">
                Sitio web creado por <a href="#" class="footer-link">360ingenierías</a> <span class="highlight">Maicao, La Guajira</span>
            </div>
        </div>
    </footer>

    <!-- Global JavaScript variables -->
    <script>
        // Menu items data
        window.menuItems = <?= json_encode($menuItems) ?>;
        
        // CSRF token for API calls
        window.CSRF_TOKEN = '<?= Auth::getCSRFToken() ?>';

        // SISTEMA DE NAVEGACIÓN DEFINITIVO
        (function() {
            'use strict';
            
            // Definir el flujo correcto de navegación
            const NAVIGATION_FLOW = {
                'orderTypeView': null, // Vista inicial, no tiene anterior
                'customerInfoView': 'orderTypeView',
                'menuView': 'customerInfoView', 
                'deliveryView': 'menuView',
                'summaryView': function() {
                    // Lógica especial para summary: depende del tipo de pedido
                    const orderType = window.appState?.orderType;
                    return orderType === 'delivery' ? 'deliveryView' : 'menuView';
                }
            };
            
            // Función para obtener la vista actual
            function getCurrentView() {
                const visibleView = document.querySelector('.view[style*="block"]');
                return visibleView ? visibleView.id : 'orderTypeView';
            }
            
            // Función para cambiar vista
            function changeView(viewId) {
                console.log('Cambiando a vista:', viewId);
                
                // Ocultar todas las vistas
                document.querySelectorAll('.view').forEach(view => {
                    view.style.display = 'none';
                });
                
                // Mostrar vista objetivo
                const targetView = document.getElementById(viewId);
                if (targetView) {
                    targetView.style.display = 'block';
                    
                    // Actualizar appState si existe
                    if (window.appState) {
                        window.appState.currentView = viewId;
                    }
                    
                    console.log('Vista cambiada exitosamente a:', viewId);
                    return true;
                } else {
                    console.error('Vista no encontrada:', viewId);
                    return false;
                }
            }
            
            // Función goBack definitiva
            function goBackCorrect() {
                const currentView = getCurrentView();
                console.log('goBack desde:', currentView);
                
                let targetView = NAVIGATION_FLOW[currentView];
                
                // Si es una función (como summaryView), ejecutarla
                if (typeof targetView === 'function') {
                    targetView = targetView();
                }
                
                // Si no hay vista anterior, ir al inicio
                if (!targetView) {
                    targetView = 'orderTypeView';
                }
                
                console.log('Navegando a:', targetView);
                changeView(targetView);
            }
            
            // Función showView definitiva
            function showViewCorrect(viewId) {
                console.log('showView llamado para:', viewId);
                
                if (window.appState && typeof window.appState.showView === 'function') {
                    window.appState.showView(viewId);
                } else {
                    changeView(viewId);
                }
            }
            
            // INTERCEPTAR TODOS LOS CLICS EN BOTONES DE ATRÁS
            document.addEventListener('click', function(e) {
                // Buscar si el elemento clickeado o su padre es un botón de atrás
                const backButton = e.target.matches('.btn-back, .btn-back-simple, [onclick*="goBack"]') ? 
                                  e.target : 
                                  e.target.closest('.btn-back, .btn-back-simple, [onclick*="goBack"]');
                
                if (backButton) {
                    console.log('Botón atrás interceptado');
                    e.preventDefault();
                    e.stopPropagation();
                    
                    // Ejecutar navegación correcta
                    goBackCorrect();
                }
            });
            
            // SOBRESCRIBIR FUNCIONES GLOBALES
            window.goBack = goBackCorrect;
            window.showView = showViewCorrect;
            
            // FUNCIÓN DE DEBUG
            window.debugNavigation = function() {
                console.log('=== DEBUG NAVEGACIÓN ===');
                console.log('Vista actual:', getCurrentView());
                console.log('AppState currentView:', window.appState?.currentView);
                console.log('Flujo de navegación:', NAVIGATION_FLOW);
                
                const visibleViews = Array.from(document.querySelectorAll('.view'))
                    .filter(v => v.style.display !== 'none')
                    .map(v => v.id);
                console.log('Vistas visibles:', visibleViews);
                console.log('========================');
            };
            
            // INICIALIZAR AL CARGAR EL DOM
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', function() {
                    console.log('Sistema de navegación definitivo inicializado');
                    changeView('orderTypeView');
                });
            } else {
                console.log('Sistema de navegación definitivo inicializado');
                changeView('orderTypeView');
            }
            
        })();
    </script>
    
    <!-- Main app JavaScript -->
    <script src="public/js/app.js"></script>
    
    <!-- Panel-specific JavaScript -->
    <script src="public/js/panels/order-type.js"></script>
    <script src="public/js/panels/customer-info.js"></script>
    <script src="public/js/panels/menu.js"></script>
    <script src="public/js/panels/delivery.js"></script>
    <script src="public/js/panels/summary.js"></script>
    
</body>

</html>