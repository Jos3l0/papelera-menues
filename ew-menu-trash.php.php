<?php
/*
Plugin Name: EW Papelera de Menús
Description: Papelera para menús clásicos y elementos de menú (incluye enlaces personalizados) con restauración y eliminación definitiva.
Version: 1.0.0
Author: EW
Text Domain: ew-menu-trash
*/

if (!defined('ABSPATH')) exit;

define('EWMT_PATH', plugin_dir_path(__FILE__));
define('EWMT_URL', plugin_dir_url(__FILE__));
define('EWMT_VER', '1.0.0');

class EW_Menu_Trash {
    public static function init() {
        add_action('init', [__CLASS__, 'load_textdomain']);
        add_action('admin_menu', [__CLASS__, 'admin_menu']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'assets']);

        add_filter('pre_delete_post', [__CLASS__, 'intercept_delete_post'], 10, 3);
        add_filter('pre_delete_term', [__CLASS__, 'intercept_delete_term'], 10, 3);

        add_action('admin_post_ewmt_trash_item', [__CLASS__, 'handle_trash_item']);
        add_action('admin_post_ewmt_restore_item', [__CLASS__, 'handle_restore_item']);
        add_action('admin_post_ewmt_delete_item', [__CLASS__, 'handle_delete_item']);

        add_action('admin_post_ewmt_trash_menu', [__CLASS__, 'handle_trash_menu']);
        add_action('admin_post_ewmt_restore_menu', [__CLASS__, 'handle_restore_menu']);
        add_action('admin_post_ewmt_delete_menu', [__CLASS__, 'handle_delete_menu']);
    }

    public static function load_textdomain() {
        load_plugin_textdomain('ew-menu-trash', false, dirname(plugin_basename(__FILE__)) . '/languages');
    }

    public static function assets($hook) {
        if ($hook !== 'tools_page_ew-menu-trash') return;
        wp_enqueue_style('ewmt-admin', EWMT_URL . 'assets/css/admin.css', [], EWMT_VER);
        wp_enqueue_script('ewmt-admin', EWMT_URL . 'assets/js/admin.js', ['jquery'], EWMT_VER, true);
    }

    public static function admin_menu() {
        add_submenu_page(
            'tools.php',
            __('Papelera de Menús', 'ew-menu-trash'),
            __('Papelera de Menús', 'ew-menu-trash'),
            'manage_options',
            'ew-menu-trash',
            [__CLASS__, 'render_admin']
        );
    }

    protected static function verify_nonce($action, $nonce_name = '_wpnonce') {
        if (!current_user_can('manage_options')) wp_die('Forbidden');
        $nonce = isset($_REQUEST[$nonce_name]) ? sanitize_text_field($_REQUEST[$nonce_name]) : '';
        if (!wp_verify_nonce($nonce, $action)) wp_die('Invalid nonce');
    }

    protected static function get_item_trash_flag($post_id) {
        return (int) get_post_meta($post_id, '_ewmt_trashed', true) === 1;
    }

    protected static function get_menu_trash_flag($term_id) {
        return (int) get_term_meta($term_id, '_ewmt_trashed', true) === 1;
    }

    protected static function soft_trash_item($post_id) {
        $post = get_post($post_id);
        if (!$post || $post->post_type !== 'nav_menu_item') return false;
        $menus = wp_get_object_terms($post_id, 'nav_menu', ['fields' => 'ids']);
        $menu_id = is_wp_error($menus) || empty($menus) ? 0 : (int) $menus[0];
        if ($menu_id) {
            wp_remove_object_terms($post_id, [$menu_id], 'nav_menu');
        }
        $data = [
            'menu_id' => $menu_id,
            'post_status' => $post->post_status,
            'meta' => get_post_meta($post_id),
        ];
        update_post_meta($post_id, '_ewmt_trash_data', $data);
        update_post_meta($post_id, '_ewmt_trashed', 1);
        wp_update_post(['ID' => $post_id, 'post_status' => 'draft']);
        return true;
    }

    protected static function restore_item($post_id) {
        $post = get_post($post_id);
        if (!$post || $post->post_type !== 'nav_menu_item') return false;
        $data = get_post_meta($post_id, '_ewmt_trash_data', true);
        if (!is_array($data)) return false;
        $menu_id = isset($data['menu_id']) ? (int) $data['menu_id'] : 0;
        if ($menu_id && term_exists((int) $menu_id, 'nav_menu')) {
            wp_set_object_terms($post_id, [$menu_id], 'nav_menu', false);
        }
        $status = isset($data['post_status']) ? $data['post_status'] : 'publish';
        wp_update_post(['ID' => $post_id, 'post_status' => $status]);
        delete_post_meta($post_id, '_ewmt_trash_data');
        delete_post_meta($post_id, '_ewmt_trashed');
        return true;
    }

    protected static function soft_trash_menu($term_id) {
        $term = get_term($term_id, 'nav_menu');
        if (!$term || is_wp_error($term)) return false;
        $locations = get_theme_mod('nav_menu_locations');
        $prev_locations = [];
        if (is_array($locations)) {
            foreach ($locations as $loc => $tid) {
                if ((int) $tid === (int) $term_id) $prev_locations[$loc] = $tid;
            }
            if (!empty($prev_locations)) {
                foreach ($prev_locations as $loc => $tid) $locations[$loc] = 0;
                set_theme_mod('nav_menu_locations', $locations);
            }
        }
        update_term_meta($term_id, '_ewmt_trashed', 1);
        update_term_meta($term_id, '_ewmt_prev_locations', $prev_locations);
        return true;
    }

    protected static function restore_menu($term_id) {
        $term = get_term($term_id, 'nav_menu');
        if (!$term || is_wp_error($term)) return false;
        $prev_locations = get_term_meta($term_id, '_ewmt_prev_locations', true);
        if (is_array($prev_locations) && !empty($prev_locations)) {
            $locations = get_theme_mod('nav_menu_locations');
            if (!is_array($locations)) $locations = [];
            foreach ($prev_locations as $loc => $tid) $locations[$loc] = (int) $term_id;
            set_theme_mod('nav_menu_locations', $locations);
        }
        delete_term_meta($term_id, '_ewmt_prev_locations');
        delete_term_meta($term_id, '_ewmt_trashed');
        return true;
    }

    public static function intercept_delete_post($delete, $post, $force_delete) {
        if (!$post || $post->post_type !== 'nav_menu_item') return $delete;
        if ($force_delete) {
            $trashed = self::get_item_trash_flag($post->ID);
            if ($trashed) return true;
            self::soft_trash_item($post->ID);
            return false;
        } else {
            $trashed = self::get_item_trash_flag($post->ID);
            if ($trashed) return true;
            self::soft_trash_item($post->ID);
            return false;
        }
    }

    public static function intercept_delete_term($delete, $term, $taxonomy) {
        if ($taxonomy !== 'nav_menu') return $delete;
        $trashed = self::get_menu_trash_flag($term);
        if ($trashed) return $delete;
        self::soft_trash_menu($term);
        return new WP_Error('ewmt_block_delete', __('Este menú fue enviado a la papelera de EW. Puede restaurarlo desde Herramientas → Papelera de Menús.', 'ew-menu-trash'));
    }

    public static function handle_trash_item() {
        self::verify_nonce('ewmt_trash_item');
        $post_id = isset($_REQUEST['post_id']) ? (int) $_REQUEST['post_id'] : 0;
        if ($post_id) self::soft_trash_item($post_id);
        wp_safe_redirect(admin_url('tools.php?page=ew-menu-trash&tab=items'));
        exit;
    }

    public static function handle_restore_item() {
        self::verify_nonce('ewmt_restore_item');
        $post_id = isset($_REQUEST['post_id']) ? (int) $_REQUEST['post_id'] : 0;
        if ($post_id) self::restore_item($post_id);
        wp_safe_redirect(admin_url('tools.php?page=ew-menu-trash&tab=items'));
        exit;
    }

    public static function handle_delete_item() {
        self::verify_nonce('ewmt_delete_item');
        $post_id = isset($_REQUEST['post_id']) ? (int) $_REQUEST['post_id'] : 0;
        if ($post_id) {
            delete_post_meta($post_id, '_ewmt_trash_data');
            delete_post_meta($post_id, '_ewmt_trashed');
            wp_delete_post($post_id, true);
        }
        wp_safe_redirect(admin_url('tools.php?page=ew-menu-trash&tab=items'));
        exit;
    }

    public static function handle_trash_menu() {
        self::verify_nonce('ewmt_trash_menu');
        $term_id = isset($_REQUEST['term_id']) ? (int) $_REQUEST['term_id'] : 0;
        if ($term_id) self::soft_trash_menu($term_id);
        wp_safe_redirect(admin_url('tools.php?page=ew-menu-trash&tab=menus'));
        exit;
    }

    public static function handle_restore_menu() {
        self::verify_nonce('ewmt_restore_menu');
        $term_id = isset($_REQUEST['term_id']) ? (int) $_REQUEST['term_id'] : 0;
        if ($term_id) self::restore_menu($term_id);
        wp_safe_redirect(admin_url('tools.php?page=ew-menu-trash&tab=menus'));
        exit;
    }

    public static function handle_delete_menu() {
        self::verify_nonce('ewmt_delete_menu');
        $term_id = isset($_REQUEST['term_id']) ? (int) $_REQUEST['term_id'] : 0;
        if ($term_id) {
            delete_term_meta($term_id, '_ewmt_prev_locations');
            delete_term_meta($term_id, '_ewmt_trashed');
            if (function_exists('wp_delete_nav_menu')) {
                wp_delete_nav_menu($term_id);
            } else {
                wp_delete_term($term_id, 'nav_menu');
            }
        }
        wp_safe_redirect(admin_url('tools.php?page=ew-menu-trash&tab=menus'));
        exit;
    }

    protected static function get_all_menus() {
        return wp_get_nav_menus();
    }

    protected static function get_menu_items($menu_id) {
        return wp_get_nav_menu_items($menu_id, ['post_status' => 'any']);
    }

    protected static function get_trashed_items() {
        $q = new WP_Query([
            'post_type' => 'nav_menu_item',
            'post_status' => ['any', 'draft'],
            'meta_query' => [
                [
                    'key' => '_ewmt_trashed',
                    'value' => 1,
                    'compare' => '='
                ]
            ],
            'posts_per_page' => 999
        ]);
        return $q->posts;
    }

    protected static function get_trashed_menus() {
        $terms = get_terms([
            'taxonomy' => 'nav_menu',
            'hide_empty' => false,
        ]);
        $trashed = [];
        foreach ($terms as $t) {
            if (self::get_menu_trash_flag($t->term_id)) $trashed[] = $t;
        }
        return $trashed;
    }

    public static function render_admin() {
        $active_tab = isset($_GET['tab']) ? sanitize_key($_GET['tab']) : 'overview';
        $menus = self::get_all_menus();
        $trashed_items = self::get_trashed_items();
        $trashed_menus = self::get_trashed_menus();
        ?>
        <div class="wrap ewmt-wrap">
            <h1><?php esc_html_e('Papelera de Menús', 'ew-menu-trash'); ?></h1>
            <h2 class="nav-tab-wrapper">
                <a href="<?php echo esc_url(admin_url('tools.php?page=ew-menu-trash&tab=overview')); ?>" class="nav-tab <?php echo $active_tab==='overview'?'nav-tab-active':''; ?>"><?php esc_html_e('Resumen', 'ew-menu-trash'); ?></a>
                <a href="<?php echo esc_url(admin_url('tools.php?page=ew-menu-trash&tab=menus')); ?>" class="nav-tab <?php echo $active_tab==='menus'?'nav-tab-active':''; ?>"><?php esc_html_e('Menús', 'ew-menu-trash'); ?></a>
                <a href="<?php echo esc_url(admin_url('tools.php?page=ew-menu-trash&tab=items')); ?>" class="nav-tab <?php echo $active_tab==='items'?'nav-tab-active':''; ?>"><?php esc_html_e('Elementos', 'ew-menu-trash'); ?></a>
            </h2>

            <?php if ($active_tab === 'overview'): ?>
                <div class="ewmt-card">
                    <h2><?php esc_html_e('Estado', 'ew-menu-trash'); ?></h2>
                    <ul class="ewmt-stats">
                        <li><?php printf(esc_html__('%d menús totales', 'ew-menu-trash'), is_array($menus)? count($menus):0); ?></li>
                        <li><?php printf(esc_html__('%d menús en papelera', 'ew-menu-trash'), count($trashed_menus)); ?></li>
                        <li><?php printf(esc_html__('%d elementos en papelera', 'ew-menu-trash'), is_array($trashed_items)? count($trashed_items):0); ?></li>
                    </ul>
                    <p><?php esc_html_e('Use las pestañas para gestionar restauraciones o eliminaciones definitivas. Los enlaces personalizados (URLs externas) están soportados.', 'ew-menu-trash'); ?></p>
                </div>
            <?php elseif ($active_tab === 'menus'): ?>
                <div class="ewmt-flex">
                    <div class="ewmt-col">
                        <h2><?php esc_html_e('Menús activos', 'ew-menu-trash'); ?></h2>
                        <table class="widefat striped">
                            <thead>
                                <tr>
                                    <th><?php esc_html_e('Nombre', 'ew-menu-trash'); ?></th>
                                    <th><?php esc_html_e('Ubicaciones', 'ew-menu-trash'); ?></th>
                                    <th><?php esc_html_e('Acciones', 'ew-menu-trash'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                if (empty($menus)) {
                                    echo '<tr><td colspan="3">'.esc_html__('No hay menús.', 'ew-menu-trash').'</td></tr>';
                                } else {
                                    $locations = get_registered_nav_menus();
                                    $loc_map = get_nav_menu_locations();
                                    foreach ($menus as $menu) {
                                        if (self::get_menu_trash_flag($menu->term_id)) continue;
                                        $used_in = [];
                                        if (is_array($loc_map)) {
                                            foreach ($loc_map as $loc_key => $tid) {
                                                if ((int)$tid === (int)$menu->term_id) $used_in[] = isset($locations[$loc_key]) ? $locations[$loc_key] : $loc_key;
                                            }
                                        }
                                        $trash_url = wp_nonce_url(
                                            admin_url('admin-post.php?action=ewmt_trash_menu&term_id='.(int)$menu->term_id),
                                            'ewmt_trash_menu'
                                        );
                                        echo '<tr>';
                                        echo '<td>'.esc_html($menu->name).'</td>';
                                        echo '<td>'.(!empty($used_in)? esc_html(implode(', ', $used_in)) : '—').'</td>';
                                        echo '<td><a class="button button-secondary" href="'.esc_url($trash_url).'">'.esc_html__('Enviar a papelera', 'ew-menu-trash').'</a></td>';
                                        echo '</tr>';
                                    }
                                }
                                ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="ewmt-col">
                        <h2><?php esc_html_e('Menús en papelera', 'ew-menu-trash'); ?></h2>
                        <table class="widefat striped">
                            <thead>
                                <tr>
                                    <th><?php esc_html_e('Nombre', 'ew-menu-trash'); ?></th>
                                    <th><?php esc_html_e('Acciones', 'ew-menu-trash'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                if (empty($trashed_menus)) {
                                    echo '<tr><td colspan="2">'.esc_html__('No hay menús en papelera.', 'ew-menu-trash').'</td></tr>';
                                } else {
                                    foreach ($trashed_menus as $menu) {
                                        $restore_url = wp_nonce_url(
                                            admin_url('admin-post.php?action=ewmt_restore_menu&term_id='.(int)$menu->term_id),
                                            'ewmt_restore_menu'
                                        );
                                        $delete_url = wp_nonce_url(
                                            admin_url('admin-post.php?action=ewmt_delete_menu&term_id='.(int)$menu->term_id),
                                            'ewmt_delete_menu'
                                        );
                                        echo '<tr>';
                                        echo '<td>'.esc_html($menu->name).'</td>';
                                        echo '<td class="ewmt-actions"><a class="button" href="'.esc_url($restore_url).'">'.esc_html__('Restaurar', 'ew-menu-trash').'</a> <a class="button button-link-delete" href="'.esc_url($delete_url).'" onclick="return confirm(\''.esc_js(__('Eliminar definitivamente este menú?', 'ew-menu-trash')).'\')">'.esc_html__('Eliminar definitivamente', 'ew-menu-trash').'</a></td>';
                                        echo '</tr>';
                                    }
                                }
                                ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php elseif ($active_tab === 'items'): ?>
                <div class="ewmt-flex">
                    <div class="ewmt-col">
                        <h2><?php esc_html_e('Elementos por menú', 'ew-menu-trash'); ?></h2>
                        <?php
                        if (empty($menus)) {
                            echo '<p>'.esc_html__('No hay menús.', 'ew-menu-trash').'</p>';
                        } else {
                            foreach ($menus as $menu) {
                                if (self::get_menu_trash_flag($menu->term_id)) continue;
                                $items = self::get_menu_items($menu->term_id);
                                echo '<div class="ewmt-card">';
                                echo '<h3>'.esc_html($menu->name).'</h3>';
                                if (empty($items)) {
                                    echo '<p>—</p>';
                                } else {
                                    echo '<table class="widefat striped"><thead><tr><th>'.esc_html__('Título', 'ew-menu-trash').'</th><th>'.esc_html__('Tipo', 'ew-menu-trash').'</th><th>'.esc_html__('URL', 'ew-menu-trash').'</th><th>'.esc_html__('Acciones', 'ew-menu-trash').'</th></tr></thead><tbody>';
                                    foreach ($items as $it) {
                                        $trashed = self::get_item_trash_flag($it->ID);
                                        if ($trashed) continue;
                                        $type = get_post_meta($it->ID, '_menu_item_type', true);
                                        $url = '';
                                        if ($type === 'custom') $url = get_post_meta($it->ID, '_menu_item_url', true);
                                        $trash_url = wp_nonce_url(
                                            admin_url('admin-post.php?action=ewmt_trash_item&post_id='.(int)$it->ID),
                                            'ewmt_trash_item'
                                        );
                                        echo '<tr>';
                                        echo '<td>'.esc_html($it->title).'</td>';
                                        echo '<td>'.esc_html($type ?: '—').'</td>';
                                        echo '<td>'.($url ? '<a href="'.esc_url($url).'" target="_blank" rel="noopener">'.esc_html($url).'</a>' : '—').'</td>';
                                        echo '<td><a class="button button-secondary" href="'.esc_url($trash_url).'">'.esc_html__('Enviar a papelera', 'ew-menu-trash').'</a></td>';
                                        echo '</tr>';
                                    }
                                    echo '</tbody></table>';
                                }
                                echo '</div>';
                            }
                        }
                        ?>
                    </div>
                    <div class="ewmt-col">
                        <h2><?php esc_html_e('Elementos en papelera', 'ew-menu-trash'); ?></h2>
                        <table class="widefat striped">
                            <thead>
                                <tr>
                                    <th><?php esc_html_e('Título', 'ew-menu-trash'); ?></th>
                                    <th><?php esc_html_e('Tipo', 'ew-menu-trash'); ?></th>
                                    <th><?php esc_html_e('URL', 'ew-menu-trash'); ?></th>
                                    <th><?php esc_html_e('Acciones', 'ew-menu-trash'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                if (empty($trashed_items)) {
                                    echo '<tr><td colspan="4">'.esc_html__('No hay elementos en papelera.', 'ew-menu-trash').'</td></tr>';
                                } else {
                                    foreach ($trashed_items as $it) {
                                        $type = get_post_meta($it->ID, '_menu_item_type', true);
                                        $url = ($type === 'custom') ? get_post_meta($it->ID, '_menu_item_url', true) : '';
                                        $restore_url = wp_nonce_url(
                                            admin_url('admin-post.php?action=ewmt_restore_item&post_id='.(int)$it->ID),
                                            'ewmt_restore_item'
                                        );
                                        $delete_url = wp_nonce_url(
                                            admin_url('admin-post.php?action=ewmt_delete_item&post_id='.(int)$it->ID),
                                            'ewmt_delete_item'
                                        );
                                        echo '<tr>';
                                        echo '<td>'.esc_html(get_the_title($it)).'</td>';
                                        echo '<td>'.esc_html($type ?: '—').'</td>';
                                        echo '<td>'.($url ? '<a href="'.esc_url($url).'" target="_blank" rel="noopener">'.esc_html($url).'</a>' : '—').'</td>';
                                        echo '<td class="ewmt-actions"><a class="button" href="'.esc_url($restore_url).'">'.esc_html__('Restaurar', 'ew-menu-trash').'</a> <a class="button button-link-delete" href="'.esc_url($delete_url).'" onclick="return confirm(\''.esc_js(__('Eliminar definitivamente este elemento?', 'ew-menu-trash')).'\')">'.esc_html__('Eliminar definitivamente', 'ew-menu-trash').'</a></td>';
                                        echo '</tr>';
                                    }
                                }
                                ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }
}

EW_Menu_Trash::init();
