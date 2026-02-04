<?php
/**
 * Plugin Name: UXNote Toggle
 * Plugin URI: https://example.com
 * Description: Active/désactive le script UXNote sur votre site avec option de restriction aux utilisateurs connectés (abonnés et admins).
 * Version: 1.0.0
 * Author: AcadéNice
 * Author URI: https://example.com
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: uxnote-toggle
 */

// Empêcher l'accès direct au fichier
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Classe principale du plugin UXNote Toggle
 */
class UXNote_Toggle {

    /**
     * Instance unique de la classe
     */
    private static $instance = null;

    /**
     * Nom de l'option pour activer le script
     */
    const OPTION_ENABLE = 'uxnote_enable_script';

    /**
     * Nom de l'option pour restreindre aux utilisateurs connectés
     */
    const OPTION_RESTRICT = 'uxnote_restrict_users';

    /**
     * URL du script UXNote
     */
    const SCRIPT_URL = 'https://github.com/ninefortyonestudio/uxnote/releases/download/v1.0.0/uxnote.min-v1.0.0.js';

    /**
     * Obtenir l'instance unique
     */
    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Constructeur
     */
    private function __construct() {
        // Ajouter le menu d'administration
        add_action('admin_menu', array($this, 'add_admin_menu'));
        
        // Enregistrer les paramètres
        add_action('admin_init', array($this, 'register_settings'));
        
        // NOUVELLE APPROCHE : Enregistrer le script avec wp_enqueue_script
        add_action('wp_enqueue_scripts', array($this, 'enqueue_uxnote_script'));
        
        // Ajouter les styles admin
        add_action('admin_enqueue_scripts', array($this, 'admin_styles'));
        
        // Hook AJAX pour vider le cache manuellement
        add_action('wp_ajax_uxnote_force_refresh', array($this, 'ajax_force_refresh'));
        
        // Enregistrer l'endpoint REST API
        add_action('rest_api_init', array($this, 'register_rest_api'));
        
        // Désactiver le cache pour les pages qui ont le script
        add_action('template_redirect', array($this, 'disable_page_cache'));
    }

    /**
     * Enregistrer l'endpoint REST API
     */
    public function register_rest_api() {
        register_rest_route('uxnote/v1', '/should-load', array(
            'methods' => 'GET',
            'callback' => array($this, 'rest_should_load'),
            'permission_callback' => '__return_true', // Public
        ));
    }

    /**
     * Endpoint REST API pour vérifier si le script doit être chargé
     */
    public function rest_should_load($request) {
        // Headers anti-cache pour l'API
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Expires: 0');
        
        // Vérifier si le script est activé
        $is_enabled = get_option(self::OPTION_ENABLE, false);
        $is_restricted = get_option(self::OPTION_RESTRICT, false);
        
        return array(
            'enabled' => $is_enabled,
            'restricted' => $is_restricted,
            'version' => get_option('uxnote_last_update', time())
        );
    }

    /**
     * Désactiver le cache des pages pour forcer le rechargement
     */
    public function disable_page_cache() {
        // Toujours envoyer des headers anti-cache pour forcer le rechargement
        if (!is_admin()) {
            nocache_headers();
        }
    }

    /**
     * Injecter un script de vérification dynamique qui charge UXNote si nécessaire
     */
    public function enqueue_uxnote_script() {
        // VÉRIFIER L'AUTHENTIFICATION ICI EN PHP (pas dans l'API)
        $is_enabled = get_option(self::OPTION_ENABLE, false);
        $is_restricted = get_option(self::OPTION_RESTRICT, false);
        $user_allowed = false;
        $current_user = wp_get_current_user();
        
        // Si restriction activée, vérifier l'authentification
        if ($is_restricted) {
            if (is_user_logged_in() && $current_user->ID > 0) {
                $allowed_roles = array('administrator', 'editor', 'author', 'contributor', 'subscriber');
                $user_roles = (array) $current_user->roles;
                
                // Vérifier si l'utilisateur a au moins un des rôles autorisés
                $has_allowed_role = !empty(array_intersect($allowed_roles, $user_roles));
                
                // Si aucun rôle trouvé, vérifier les capacités (pour les super admins)
                if (!$has_allowed_role && current_user_can('read')) {
                    $has_allowed_role = true;
                }
                
                $user_allowed = $has_allowed_role;
            } else {
                $user_allowed = false;
            }
        } else {
            // Pas de restriction = tout le monde peut voir
            $user_allowed = true;
        }
        
        // Passer les informations au JavaScript
        $rest_url = rest_url('uxnote/v1/should-load');
        $version = get_option('uxnote_last_update', time());
        $script_url = self::SCRIPT_URL;
        $current_user = wp_get_current_user();
        
        ?>
        <script id="uxnote-loader">
        (function() {
            // Informations d'authentification calculées en PHP
            var phpAuth = {
                userAllowed: <?php echo $user_allowed ? 'true' : 'false'; ?>,
                isLoggedIn: <?php echo is_user_logged_in() ? 'true' : 'false'; ?>,
                userId: <?php echo $current_user->ID; ?>,
                userRoles: <?php echo json_encode((array) $current_user->roles); ?>
            };
            
            console.log('UXNote: Auth PHP -', phpAuth);
            
            // Vérifier via l'API si le script est activé (pour détecter les changements en temps réel)
            var xhr = new XMLHttpRequest();
            xhr.open('GET', '<?php echo esc_js($rest_url); ?>?_=' + Date.now(), true);
            xhr.onload = function() {
                if (xhr.status === 200) {
                    try {
                        var response = JSON.parse(xhr.responseText);
                        console.log('UXNote API Response:', response);
                        
                        // Vérifier si le script est activé
                        if (!response.enabled) {
                            console.log('UXNote: Script désactivé');
                            return;
                        }
                        
                        // Vérifier si restriction activée
                        if (response.restricted) {
                            if (!phpAuth.userAllowed) {
                                if (!phpAuth.isLoggedIn) {
                                    console.log('UXNote: Script restreint - Utilisateur non connecté');
                                } else {
                                    console.log('UXNote: Script restreint - Rôle non autorisé', phpAuth.userRoles);
                                }
                                return;
                            }
                            console.log('UXNote: Utilisateur autorisé (ID: ' + phpAuth.userId + ')');
                        }
                        
                        // Charger le script UXNote
                        var script = document.createElement('script');
                        script.src = '<?php echo esc_js($script_url); ?>?v=' + response.version;
                        script.id = 'uxnote-script';
                        document.head.appendChild(script);
                        console.log('UXNote: Script chargé dynamiquement');
                        
                    } catch(e) {
                        console.error('UXNote: Erreur de parsing', e);
                    }
                } else {
                    console.error('UXNote: Erreur HTTP', xhr.status);
                }
            };
            xhr.onerror = function() {
                console.error('UXNote: Erreur de connexion à l\'API');
            };
            xhr.send();
        })();
        </script>
        <?php
    }

    /**
     * Ajouter le menu dans l'administration
     */
    public function add_admin_menu() {
        add_options_page(
            __('UXNote Toggle', 'uxnote-toggle'),
            __('UXNote Toggle', 'uxnote-toggle'),
            'manage_options',
            'uxnote-toggle',
            array($this, 'render_settings_page')
        );
    }

    /**
     * Enregistrer les paramètres
     */
    public function register_settings() {
        register_setting(
            'uxnote_toggle_settings',
            self::OPTION_ENABLE,
            array(
                'type' => 'boolean',
                'default' => false,
                'sanitize_callback' => array($this, 'sanitize_and_update_timestamp')
            )
        );

        register_setting(
            'uxnote_toggle_settings',
            self::OPTION_RESTRICT,
            array(
                'type' => 'boolean',
                'default' => false,
                'sanitize_callback' => array($this, 'sanitize_and_update_timestamp')
            )
        );

        add_settings_section(
            'uxnote_main_section',
            __('Configuration du script UXNote', 'uxnote-toggle'),
            array($this, 'section_callback'),
            'uxnote-toggle'
        );

        add_settings_field(
            self::OPTION_ENABLE,
            __('Activer le script UXNote', 'uxnote-toggle'),
            array($this, 'render_enable_checkbox'),
            'uxnote-toggle',
            'uxnote_main_section'
        );

        add_settings_field(
            self::OPTION_RESTRICT,
            __('Restreindre aux utilisateurs connectés', 'uxnote-toggle'),
            array($this, 'render_restrict_checkbox'),
            'uxnote-toggle',
            'uxnote_main_section'
        );
    }

    /**
     * Sanitiser et mettre à jour le timestamp + vider tous les caches
     */
    public function sanitize_and_update_timestamp($value) {
        // Mettre à jour le timestamp pour forcer le rechargement
        update_option('uxnote_last_update', time());
        
        // Vider TOUS les caches possibles
        $this->clear_all_caches();
        
        return rest_sanitize_boolean($value);
    }

    /**
     * Vider tous les caches possibles
     */
    private function clear_all_caches() {
        // Cache WordPress natif
        if (function_exists('wp_cache_flush')) {
            wp_cache_flush();
        }
        
        // WP Super Cache
        if (function_exists('wp_cache_clear_cache')) {
            wp_cache_clear_cache();
        }
        
        // W3 Total Cache
        if (function_exists('w3tc_flush_all')) {
            w3tc_flush_all();
        }
        
        // WP Rocket
        if (function_exists('rocket_clean_domain')) {
            rocket_clean_domain();
        }
        if (function_exists('rocket_clean_minify')) {
            rocket_clean_minify();
        }
        
        // LiteSpeed Cache
        if (class_exists('LiteSpeed_Cache_API') && method_exists('LiteSpeed_Cache_API', 'purge_all')) {
            LiteSpeed_Cache_API::purge_all();
        }
        
        // WP Fastest Cache
        if (function_exists('wpfc_clear_all_cache')) {
            wpfc_clear_all_cache(true);
        }
        
        // Autoptimize
        if (class_exists('autoptimizeCache')) {
            autoptimizeCache::clearall();
        }
        
        // Cache Enabler
        if (class_exists('Cache_Enabler')) {
            Cache_Enabler::clear_total_cache();
        }
        
        // SG Optimizer (SiteGround)
        if (function_exists('sg_cachepress_purge_cache')) {
            sg_cachepress_purge_cache();
        }
        
        // Vider le cache des rewrites
        flush_rewrite_rules();
    }

    /**
     * AJAX pour forcer le rechargement
     */
    public function ajax_force_refresh() {
        check_ajax_referer('uxnote_force_refresh', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Permission denied');
        }
        
        // Mettre à jour le timestamp
        update_option('uxnote_last_update', time());
        
        // Vider tous les caches
        $this->clear_all_caches();
        
        wp_send_json_success('Cache vidé et version mise à jour');
    }

    /**
     * Callback de la section
     */
    public function section_callback() {
        echo '<p>' . esc_html__('Configurez les options du script UXNote ci-dessous.', 'uxnote-toggle') . '</p>';
    }

    /**
     * Afficher la case à cocher pour activer le script
     */
    public function render_enable_checkbox() {
        $value = get_option(self::OPTION_ENABLE, false);
        ?>
        <label class="uxnote-toggle-switch">
            <input type="checkbox" 
                   name="<?php echo esc_attr(self::OPTION_ENABLE); ?>" 
                   value="1" 
                   <?php checked($value, true); ?>>
            <span class="uxnote-toggle-slider"></span>
        </label>
        <p class="description">
            <?php esc_html_e('Si coché, le script UXNote sera ajouté à toutes les pages du site.', 'uxnote-toggle'); ?>
        </p>
        <p class="description">
            <code><?php echo esc_html(self::SCRIPT_URL); ?></code>
        </p>
        <?php
    }

    /**
     * Afficher la case à cocher pour restreindre aux utilisateurs
     */
    public function render_restrict_checkbox() {
        $value = get_option(self::OPTION_RESTRICT, false);
        ?>
        <label class="uxnote-toggle-switch">
            <input type="checkbox" 
                   name="<?php echo esc_attr(self::OPTION_RESTRICT); ?>" 
                   value="1" 
                   <?php checked($value, true); ?>>
            <span class="uxnote-toggle-slider"></span>
        </label>
        <p class="description">
            <?php esc_html_e('Si coché, seuls les abonnés et les administrateurs connectés verront le script.', 'uxnote-toggle'); ?>
        </p>
        <p class="description">
            <strong><?php esc_html_e('Rôles autorisés :', 'uxnote-toggle'); ?></strong> 
            <?php esc_html_e('Administrateur, Éditeur, Auteur, Contributeur, Abonné', 'uxnote-toggle'); ?>
        </p>
        <?php
    }

    /**
     * Afficher la page de paramètres
     */
    public function render_settings_page() {
        if (!current_user_can('manage_options')) {
            return;
        }

        // Afficher les messages de mise à jour
        if (isset($_GET['settings-updated'])) {
            add_settings_error(
                'uxnote_messages',
                'uxnote_message',
                __('Paramètres enregistrés et cache vidé. Les changements sont actifs immédiatement.', 'uxnote-toggle'),
                'updated'
            );
        }

        settings_errors('uxnote_messages');
        ?>
        <div class="wrap uxnote-admin-wrap">
            <h1><?php echo esc_html(get_admin_page_title()); ?></h1>
            
            <div class="uxnote-status-box">
                <?php $this->render_status_box(); ?>
            </div>

            <form action="options.php" method="post">
                <?php
                settings_fields('uxnote_toggle_settings');
                do_settings_sections('uxnote-toggle');
                submit_button(__('Enregistrer les modifications', 'uxnote-toggle'));
                ?>
            </form>
            
            <div class="uxnote-actions-box">
                <h3><?php esc_html_e('Actions de maintenance', 'uxnote-toggle'); ?></h3>
                <p><?php esc_html_e('Si les changements ne sont pas visibles immédiatement, utilisez ce bouton :', 'uxnote-toggle'); ?></p>
                <button type="button" class="button button-secondary" id="uxnote-force-refresh">
                    🔄 <?php esc_html_e('Forcer le rechargement', 'uxnote-toggle'); ?>
                </button>
                <span id="uxnote-refresh-status"></span>
            </div>
        </div>
        <?php
    }

    /**
     * Afficher la boîte de statut
     */
    private function render_status_box() {
        $is_enabled = get_option(self::OPTION_ENABLE, false);
        $is_restricted = get_option(self::OPTION_RESTRICT, false);
        $last_update = get_option('uxnote_last_update', 0);
        
        $status_class = $is_enabled ? 'uxnote-status-active' : 'uxnote-status-inactive';
        $status_text = $is_enabled ? __('Actif', 'uxnote-toggle') : __('Inactif', 'uxnote-toggle');
        ?>
        <div class="uxnote-status <?php echo esc_attr($status_class); ?>">
            <h3><?php esc_html_e('Statut actuel', 'uxnote-toggle'); ?></h3>
            <p>
                <strong><?php esc_html_e('Script UXNote :', 'uxnote-toggle'); ?></strong> 
                <span class="status-badge"><?php echo esc_html($status_text); ?></span>
            </p>
            <?php if ($is_enabled && $is_restricted) : ?>
                <p>
                    <strong><?php esc_html_e('Visibilité :', 'uxnote-toggle'); ?></strong> 
                    <?php esc_html_e('Utilisateurs connectés uniquement', 'uxnote-toggle'); ?>
                </p>
            <?php elseif ($is_enabled) : ?>
                <p>
                    <strong><?php esc_html_e('Visibilité :', 'uxnote-toggle'); ?></strong> 
                    <?php esc_html_e('Tous les visiteurs', 'uxnote-toggle'); ?>
                </p>
            <?php endif; ?>
            <?php if ($last_update > 0) : ?>
                <p>
                    <strong><?php esc_html_e('Dernière mise à jour :', 'uxnote-toggle'); ?></strong> 
                    <?php echo esc_html(date_i18n(get_option('date_format') . ' ' . get_option('time_format'), $last_update)); ?>
                </p>
            <?php endif; ?>
        </div>
        
        <div class="uxnote-info-box">
            <h4>ℹ️ <?php esc_html_e('Comment ça fonctionne', 'uxnote-toggle'); ?></h4>
            <ul>
                <li><?php esc_html_e('Le cache est automatiquement vidé à chaque modification', 'uxnote-toggle'); ?></li>
                <li><?php esc_html_e('Un timestamp unique force le navigateur à recharger le script', 'uxnote-toggle'); ?></li>
                <li><?php esc_html_e('Les pages envoient des headers anti-cache pour éviter les problèmes', 'uxnote-toggle'); ?></li>
                <li><?php esc_html_e('Si vous avez un CDN (Cloudflare), videz son cache manuellement', 'uxnote-toggle'); ?></li>
            </ul>
        </div>
        <?php
    }

    /**
     * Ajouter les styles admin et le JavaScript
     */
    public function admin_styles($hook) {
        if ('settings_page_uxnote-toggle' !== $hook) {
            return;
        }
        ?>
        <style>
            .uxnote-admin-wrap {
                max-width: 800px;
            }
            
            .uxnote-status-box {
                margin: 20px 0;
            }
            
            .uxnote-status {
                padding: 15px 20px;
                border-radius: 5px;
                border-left: 4px solid;
            }
            
            .uxnote-status-active {
                background: #d4edda;
                border-color: #28a745;
            }
            
            .uxnote-status-inactive {
                background: #f8d7da;
                border-color: #dc3545;
            }
            
            .uxnote-status h3 {
                margin-top: 0;
            }
            
            .status-badge {
                display: inline-block;
                padding: 3px 10px;
                border-radius: 3px;
                font-weight: bold;
                color: #fff;
            }
            
            .uxnote-status-active .status-badge {
                background: #28a745;
            }
            
            .uxnote-status-inactive .status-badge {
                background: #dc3545;
            }
            
            /* Toggle Switch Style */
            .uxnote-toggle-switch {
                position: relative;
                display: inline-block;
                width: 50px;
                height: 26px;
            }
            
            .uxnote-toggle-switch input {
                opacity: 0;
                width: 0;
                height: 0;
            }
            
            .uxnote-toggle-slider {
                position: absolute;
                cursor: pointer;
                top: 0;
                left: 0;
                right: 0;
                bottom: 0;
                background-color: #ccc;
                transition: .4s;
                border-radius: 26px;
            }
            
            .uxnote-toggle-slider:before {
                position: absolute;
                content: "";
                height: 20px;
                width: 20px;
                left: 3px;
                bottom: 3px;
                background-color: white;
                transition: .4s;
                border-radius: 50%;
            }
            
            .uxnote-toggle-switch input:checked + .uxnote-toggle-slider {
                background-color: #2196F3;
            }
            
            .uxnote-toggle-switch input:checked + .uxnote-toggle-slider:before {
                transform: translateX(24px);
            }
            
            .form-table td {
                padding: 15px 10px;
            }
            
            .form-table td p.description {
                margin-top: 8px;
            }
            
            .form-table td code {
                font-size: 11px;
                background: #f0f0f1;
                padding: 3px 6px;
                display: inline-block;
                margin-top: 5px;
            }
            
            .uxnote-info-box {
                background: #e7f3ff;
                border: 1px solid #0073aa;
                border-radius: 5px;
                padding: 15px 20px;
                margin-top: 20px;
            }
            
            .uxnote-info-box h4 {
                margin-top: 0;
                color: #0073aa;
            }
            
            .uxnote-info-box ul {
                margin-left: 20px;
            }
            
            .uxnote-info-box li {
                margin-bottom: 5px;
            }
            
            .uxnote-actions-box {
                background: #fff;
                border: 1px solid #ccc;
                border-radius: 5px;
                padding: 15px 20px;
                margin-top: 20px;
            }
            
            .uxnote-actions-box h3 {
                margin-top: 0;
            }
            
            #uxnote-refresh-status {
                margin-left: 10px;
                font-weight: bold;
            }
            
            #uxnote-refresh-status.success {
                color: #28a745;
            }
            
            #uxnote-refresh-status.error {
                color: #dc3545;
            }
        </style>
        
        <script>
        jQuery(document).ready(function($) {
            $('#uxnote-force-refresh').on('click', function(e) {
                e.preventDefault();
                
                var $button = $(this);
                var $status = $('#uxnote-refresh-status');
                
                $button.prop('disabled', true).text('⏳ Rechargement en cours...');
                $status.removeClass('success error').text('Vidage du cache...');
                
                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    data: {
                        action: 'uxnote_force_refresh',
                        nonce: '<?php echo wp_create_nonce('uxnote_force_refresh'); ?>'
                    },
                    success: function(response) {
                        console.log('Response:', response);
                        if (response.success) {
                            $status.addClass('success').text('✓ Cache vidé ! Rechargement de la page...');
                            // Recharger immédiatement
                            setTimeout(function() {
                                window.location.reload(true); // true = forcer depuis le serveur
                            }, 500);
                        } else {
                            $button.prop('disabled', false).text('🔄 Forcer le rechargement');
                            $status.addClass('error').text('❌ Erreur: ' + (response.data || 'Inconnue'));
                        }
                    },
                    error: function(xhr, status, error) {
                        console.error('AJAX Error:', status, error);
                        $button.prop('disabled', false).text('🔄 Forcer le rechargement');
                        $status.addClass('error').text('❌ Erreur de connexion');
                    }
                });
            });
        });
        </script>
        <?php
    }

    /**
     * Actions lors de l'activation du plugin
     */
    public static function activate() {
        // Ajouter les options par défaut
        add_option(self::OPTION_ENABLE, false);
        add_option(self::OPTION_RESTRICT, false);
        add_option('uxnote_last_update', time());
    }

    /**
     * Actions lors de la désactivation du plugin
     */
    public static function deactivate() {
        // Vider le cache une dernière fois
        if (function_exists('wp_cache_flush')) {
            wp_cache_flush();
        }
    }
}

// Hooks d'activation et désactivation
register_activation_hook(__FILE__, array('UXNote_Toggle', 'activate'));
register_deactivation_hook(__FILE__, array('UXNote_Toggle', 'deactivate'));

// Initialiser le plugin
function uxnote_toggle_init() {
    UXNote_Toggle::get_instance();
}
add_action('plugins_loaded', 'uxnote_toggle_init');
