<?php
/*
Plugin Name: LangoGroups
Description: Manages user roles and automatically assigns roles based on quiz results.
Version: 3.0
Author: LangoSpot
*/

if ( ! defined( 'ABSPATH' ) ) exit;

// ─── Activation / Deactivation ───────────────────────────────────────────────

register_activation_hook( __FILE__, 'lg_create_update_log_table' );
register_deactivation_hook( __FILE__, 'lg_deactivate_plugin' );

function lg_create_update_log_table(): void {
    global $wpdb;
    $table_name      = $wpdb->prefix . 'aysquiz_updates';
    $charset_collate = $wpdb->get_charset_collate();
    $sql = "CREATE TABLE IF NOT EXISTS {$table_name} (
        id        mediumint(9) NOT NULL AUTO_INCREMENT,
        report_id mediumint(9) NOT NULL,
        score     int          NOT NULL,
        PRIMARY KEY (id),
        UNIQUE KEY report_id (report_id)
    ) {$charset_collate};";
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta( $sql );
}

function lg_deactivate_plugin(): void {
    wp_clear_scheduled_hook( 'lg_check_score_updates' );
    delete_transient( 'lg_quiz_role_assignment' );
    delete_transient( 'lg_cron_scheduled' );
}

// ─── Plugin class ────────────────────────────────────────────────────────────

if ( ! class_exists( 'LangoGroups' ) ) :

class LangoGroups {

    private static ?self $instance = null;

    private const OPTION_ROLE_ASSIGNMENT = 'lg_quiz_role_assignment';
    private const OPTION_ROLE_MESSAGES   = 'lg_role_messages';
    private const TRANSIENT_TTL          = 12 * HOUR_IN_SECONDS;
    private const SCORE_RANGES           = [
        '0-20'   => 'From 0 to 20',
        '21-40'  => 'From 21 to 40',
        '41-55'  => 'From 41 to 55',
        '56-70'  => 'From 56 to 70',
        '71-85'  => 'From 71 to 85',
        '86-100' => 'From 86 to 100',
    ];

    public static function get_instance(): self {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action( 'admin_menu',                   [ $this, 'register_admin_menu' ] );
        add_action( 'admin_enqueue_scripts',        [ $this, 'enqueue_admin_scripts' ] );
        add_action( 'wp_ajax_lg_update_user_roles', [ $this, 'ajax_update_user_roles' ] );
        add_shortcode( 'user_role',           [ $this, 'shortcode_user_role' ] );
        add_shortcode( 'custom_role_message', [ $this, 'shortcode_role_message' ] );
        add_action( 'ays_finish_quiz',        [ $this, 'on_quiz_finished' ], 10, 1 );
        add_action( 'wp',                     [ $this, 'schedule_cron_jobs' ] );
        add_action( 'lg_check_score_updates', [ $this, 'check_for_score_updates' ] );
        add_filter( 'cron_schedules',         [ $this, 'add_cron_schedules' ] );
    }

    // ── Cron ─────────────────────────────────────────────────────────────────

    public function add_cron_schedules( array $schedules ): array {
        $schedules['one_minute'] = [
            'interval' => MINUTE_IN_SECONDS,
            'display'  => __( 'Every 1 Minute' ),
        ];
        return $schedules;
    }

    public function schedule_cron_jobs(): void {
        // wp_next_scheduled() queries the DB on every page load — guard it with a
        // short-lived transient so the check only runs once per hour at most.
        if ( get_transient( 'lg_cron_scheduled' ) ) return;

        if ( ! wp_next_scheduled( 'lg_check_score_updates' ) ) {
            wp_schedule_event( time(), 'one_minute', 'lg_check_score_updates' );
        }
        set_transient( 'lg_cron_scheduled', 1, HOUR_IN_SECONDS );
    }

    /**
     * Runs every minute. Finds quiz reports with no corresponding row in
     * aysquiz_updates (not yet processed) and assigns roles accordingly.
     */
    public function check_for_score_updates(): void {
        global $wpdb;

        $reports_table = $wpdb->prefix . 'aysquiz_reports';
        $updates_table = $wpdb->prefix . 'aysquiz_updates';

        // LEFT JOIN: rows without a match in updates = not yet processed.
        // LIMIT 50 prevents timeouts when a large backlog has accumulated.
        $new_scores = $wpdb->get_results(
            "SELECT r.id, r.user_id, r.score
               FROM {$reports_table} r
          LEFT JOIN {$updates_table} u ON r.id = u.report_id
              WHERE u.report_id IS NULL
              LIMIT 50"
        );

        foreach ( $new_scores as $row ) {
            // Insert first to prevent concurrent runs from double-assigning
            $wpdb->insert(
                $updates_table,
                [ 'report_id' => (int) $row->id, 'score' => (int) $row->score ],
                [ '%d', '%d' ]
            );

            $this->assign_role_for_score( (int) $row->user_id, (int) $row->score );
        }
    }

    // ── Role assignment ───────────────────────────────────────────────────────

    /**
     * Assigns the appropriate role to a user based on their quiz score.
     * Only acts when the user is still a plain subscriber — never downgrades
     * a user who already has a meaningful role.
     */
    public function assign_role_for_score( int $user_id, int $score ): void {
        $user = get_userdata( $user_id );
        if ( ! $user ) return;

        if ( ! in_array( 'subscriber', (array) $user->roles, true ) ) return;

        $role_assignment = get_transient( self::OPTION_ROLE_ASSIGNMENT );
        if ( $role_assignment === false ) {
            $role_assignment = get_option( self::OPTION_ROLE_ASSIGNMENT, [] );
            set_transient( self::OPTION_ROLE_ASSIGNMENT, $role_assignment, self::TRANSIENT_TTL );
        }

        $roles_to_assign = [];
        foreach ( $role_assignment as $range => $roles ) {
            [ $min, $max ] = array_map( 'intval', explode( '-', $range ) );
            if ( $score >= $min && $score <= $max ) {
                $roles_to_assign = (array) $roles;
                break;
            }
        }

        if ( empty( $roles_to_assign ) ) return;

        foreach ( $user->roles as $role ) {
            $user->remove_role( $role );
        }
        foreach ( $roles_to_assign as $role ) {
            $user->add_role( $role );
        }
    }

    public function on_quiz_finished( array $quiz_data ): void {
        $user_id = get_current_user_id();
        $score   = isset( $quiz_data['user_score'] ) ? (int) $quiz_data['user_score'] : -1;
        if ( $user_id > 0 && $score >= 0 && $score <= 100 ) {
            $this->assign_role_for_score( $user_id, $score );
        }
    }

    // ── Admin menu ────────────────────────────────────────────────────────────

    public function register_admin_menu(): void {
        add_menu_page(
            'Roles Management', 'Roles', 'manage_options',
            'lg-roles', [ $this, 'page_roles' ],
            'dashicons-groups', 6
        );
        add_submenu_page(
            'lg-roles', 'Quiz Role Assignment', 'Quiz Role Assignment',
            'manage_options', 'lg-quiz-role-assignment', [ $this, 'page_quiz_role_assignment' ]
        );
        add_submenu_page(
            'lg-roles', 'Role Messages', 'Role Messages',
            'manage_options', 'lg-role-messages', [ $this, 'page_role_messages' ]
        );
    }

    public function enqueue_admin_scripts( string $hook ): void {
        static $valid_hooks = [
            'toplevel_page_lg-roles',
            'roles_page_lg-quiz-role-assignment',
            'roles_page_lg-role-messages',
        ];
        if ( ! in_array( $hook, $valid_hooks, true ) ) return;

        wp_enqueue_script(
            'lg-admin-js',
            plugin_dir_url( __FILE__ ) . 'js/lg-admin.js',
            [ 'jquery' ], '2.0', true
        );
        wp_localize_script( 'lg-admin-js', 'lg_quiz_data', [
            'ajaxurl' => admin_url( 'admin-ajax.php' ),
            'nonce'   => wp_create_nonce( 'lg_quiz_nonce' ),
        ] );
    }

    // ── Admin pages ───────────────────────────────────────────────────────────

    public function page_roles(): void {
        if ( ! current_user_can( 'manage_options' ) ) return;

        if (
            $_SERVER['REQUEST_METHOD'] === 'POST'
            && isset( $_POST['user_data'] )
            && check_admin_referer( 'lg_save_roles', 'lg_roles_nonce' )
        ) {
            foreach ( (array) $_POST['user_data'] as $raw_id => $data ) {
                $user_id      = absint( $raw_id );
                $display_name = sanitize_text_field( $data['display_name'] ?? '' );
                $student_idk  = sanitize_text_field( $data['student_idk']  ?? '' );
                $new_role     = sanitize_key( $data['role'] ?? '' );

                if ( ! $user_id ) continue;

                wp_update_user( [ 'ID' => $user_id, 'display_name' => $display_name ] );
                update_user_meta( $user_id, 'student_idk', $student_idk );

                $user = new WP_User( $user_id );
                foreach ( $user->roles as $role ) $user->remove_role( $role );
                $user->add_role( $new_role );
            }
            echo '<div class="notice notice-success"><p>Changes saved.</p></div>';
        }

        $all_roles = wp_roles()->roles;

        // ── Single query for all users, then group by role in PHP ─────────────
        // get_users() called once instead of once-per-role.
        $all_users = get_users( [ 'number' => -1, 'orderby' => 'ID', 'order' => 'ASC' ] );

        // Pre-warm user-meta cache for every user in one query so that
        // subsequent get_user_meta('student_idk') calls are served from memory.
        update_meta_cache( 'user', wp_list_pluck( $all_users, 'ID' ) );

        // ── Derived-table JOIN replaces correlated subquery ────────────────────
        // Old: correlated subquery re-executes once per row in aysquiz_reports.
        // New: GROUP BY runs a single pass, then the outer query hits only the
        //      matching rows via index — O(n) → O(1 pass + index seek).
        global $wpdb;
        $quiz_scores = [];
        $score_rows  = $wpdb->get_results(
            "SELECT r.user_id, r.score
               FROM {$wpdb->prefix}aysquiz_reports r
         INNER JOIN (
                        SELECT user_id, MAX(id) AS max_id
                          FROM {$wpdb->prefix}aysquiz_reports
                      GROUP BY user_id
                    ) latest ON r.id = latest.max_id",
            ARRAY_A
        );
        foreach ( $score_rows as $row ) {
            $quiz_scores[ (int) $row['user_id'] ] = $row['score'];
        }
        ?>
        <div class="wrap">
        <h1>Roles Management</h1>
        <button id="lg-update-roles" class="button">Update User Roles</button>

        <?php foreach ( $all_roles as $role_key => $role ) :
            // Filter in PHP — no extra DB query per role
            $users = array_filter( $all_users, fn( $u ) => in_array( $role_key, $u->roles, true ) );
            if ( empty( $users ) ) continue;
        ?>
        <h2><?= esc_html( $role['name'] ) ?></h2>
        <form method="post">
            <?php wp_nonce_field( 'lg_save_roles', 'lg_roles_nonce' ); ?>
            <table class="widefat fixed" cellspacing="0">
                <thead>
                    <tr>
                        <th>Username</th>
                        <th>Display Name</th>
                        <th>Student IDK</th>
                        <th>Role</th>
                        <th>Quiz Score</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ( $users as $user ) :
                        $uid   = $user->ID;
                        $idk   = get_user_meta( $uid, 'student_idk', true );
                        $score = $quiz_scores[ $uid ] ?? null;
                    ?>
                    <tr>
                        <td><?= esc_html( $user->user_login ) ?></td>
                        <td><input type="text"
                                   name="user_data[<?= esc_attr( $uid ) ?>][display_name]"
                                   value="<?= esc_attr( $user->display_name ) ?>"></td>
                        <td><input type="text"
                                   name="user_data[<?= esc_attr( $uid ) ?>][student_idk]"
                                   value="<?= esc_attr( $idk ) ?>"></td>
                        <td>
                            <select name="user_data[<?= esc_attr( $uid ) ?>][role]">
                                <?php foreach ( $all_roles as $rk => $rv ) : ?>
                                <option value="<?= esc_attr( $rk ) ?>"
                                    <?= selected( in_array( $rk, $user->roles, true ), true, false ) ?>>
                                    <?= esc_html( $rv['name'] ) ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                        <td><?= $score !== null ? esc_html( $score ) : '–' ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <p><input type="submit" class="button-primary" value="Save Changes"></p>
        </form>
        <?php endforeach; ?>
        </div>
        <?php
    }

    public function page_quiz_role_assignment(): void {
        if ( ! current_user_can( 'manage_options' ) ) return;

        $all_roles = wp_roles()->roles;

        if (
            $_SERVER['REQUEST_METHOD'] === 'POST'
            && isset( $_POST['quiz_role_assignment'] )
            && check_admin_referer( 'lg_save_quiz_roles', 'lg_quiz_roles_nonce' )
        ) {
            $sanitized      = [];
            $assigned_roles = [];
            $valid          = true;

            foreach ( (array) $_POST['quiz_role_assignment'] as $range => $roles ) {
                $range = sanitize_text_field( $range );
                $roles = array_map( 'sanitize_key', (array) $roles );

                foreach ( $roles as $role ) {
                    if ( isset( $assigned_roles[ $role ] ) ) {
                        $valid = false;
                        break 2;
                    }
                    $assigned_roles[ $role ] = true;
                }
                $sanitized[ $range ] = $roles;
            }

            if ( $valid ) {
                update_option( self::OPTION_ROLE_ASSIGNMENT, $sanitized );
                set_transient( self::OPTION_ROLE_ASSIGNMENT, $sanitized, self::TRANSIENT_TTL );
                echo '<div class="notice notice-success"><p>Changes saved.</p></div>';
            } else {
                echo '<div class="notice notice-error"><p>Each role can only be assigned to one score range.</p></div>';
            }
        }

        $quiz_role_assignment = get_transient( self::OPTION_ROLE_ASSIGNMENT );
        if ( $quiz_role_assignment === false ) {
            $quiz_role_assignment = get_option( self::OPTION_ROLE_ASSIGNMENT, [] );
            set_transient( self::OPTION_ROLE_ASSIGNMENT, $quiz_role_assignment, self::TRANSIENT_TTL );
        }
        ?>
        <div class="wrap">
        <h1>Quiz Role Assignment</h1>
        <form method="post" id="quiz-role-assignment-form">
            <?php wp_nonce_field( 'lg_save_quiz_roles', 'lg_quiz_roles_nonce' ); ?>
            <table class="form-table">
                <tr><th>Score Range</th><th>Roles</th></tr>
                <?php foreach ( self::SCORE_RANGES as $range => $label ) : ?>
                <tr>
                    <td id="label-<?= esc_attr( $range ) ?>"><?= esc_html( $label ) ?></td>
                    <td>
                        <select name="quiz_role_assignment[<?= esc_attr( $range ) ?>][]"
                                multiple class="quiz-role-select"
                                data-range="<?= esc_attr( $range ) ?>">
                            <?php foreach ( $all_roles as $rk => $rv ) :
                                $sel = isset( $quiz_role_assignment[ $range ] )
                                    && in_array( $rk, $quiz_role_assignment[ $range ], true ); ?>
                            <option value="<?= esc_attr( $rk ) ?>"
                                <?= selected( $sel, true, false ) ?>>
                                <?= esc_html( $rv['name'] ) ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="selected-roles" data-range="<?= esc_attr( $range ) ?>">
                            <?php if ( isset( $quiz_role_assignment[ $range ] ) ) :
                                foreach ( $quiz_role_assignment[ $range ] as $rk ) : ?>
                            <span class="role-tag" data-role="<?= esc_attr( $rk ) ?>">
                                <?= esc_html( $all_roles[ $rk ]['name'] ?? $rk ) ?>
                            </span>
                            <?php endforeach; endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </table>
            <p><input type="submit" class="button-primary" value="Save Changes"></p>
        </form>
        </div>
        <?php
    }

    public function page_role_messages(): void {
        if ( ! current_user_can( 'manage_options' ) ) return;

        if (
            $_SERVER['REQUEST_METHOD'] === 'POST'
            && isset( $_POST['role_messages'] )
            && check_admin_referer( 'lg_save_role_messages', 'lg_role_messages_nonce' )
        ) {
            $sanitized = array_map( 'sanitize_text_field', (array) $_POST['role_messages'] );
            update_option( self::OPTION_ROLE_MESSAGES, $sanitized );
            echo '<div class="notice notice-success"><p>Changes saved.</p></div>';
        }

        $all_roles     = wp_roles()->roles;
        $role_messages = get_option( self::OPTION_ROLE_MESSAGES, [] );
        ?>
        <div class="wrap">
        <h1>Role Messages</h1>
        <form method="post" id="role-messages-form">
            <?php wp_nonce_field( 'lg_save_role_messages', 'lg_role_messages_nonce' ); ?>
            <table class="form-table">
                <?php foreach ( $all_roles as $rk => $rv ) : ?>
                <tr>
                    <th scope="row"><?= esc_html( $rv['name'] ) ?></th>
                    <td>
                        <input type="text"
                               name="role_messages[<?= esc_attr( $rk ) ?>]"
                               value="<?= esc_attr( $role_messages[ $rk ] ?? '' ) ?>"
                               class="regular-text">
                    </td>
                </tr>
                <?php endforeach; ?>
            </table>
            <p><input type="submit" class="button-primary" value="Save Changes"></p>
        </form>
        </div>
        <?php
    }

    // ── AJAX ──────────────────────────────────────────────────────────────────

    public function ajax_update_user_roles(): void {
        check_ajax_referer( 'lg_quiz_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'Unauthorized.' ], 403 );
        }
        $this->check_for_score_updates();
        wp_send_json_success( [ 'message' => 'User roles updated successfully.' ] );
    }

    // ── Shortcodes ────────────────────────────────────────────────────────────

    public function shortcode_user_role(): string {
        if ( ! is_user_logged_in() ) return '';

        $user  = wp_get_current_user();
        $roles = array_values( $user->roles );

        if ( ! isset( $roles[0] ) ) return '';

        $text = $roles[0] === 'subscriber'
            ? 'اختبر لتحديد مجموعتك'
            : ucfirst( $roles[0] );

        return '<span style="font-family:\'Almarai\',sans-serif;font-size:26px">'
            . esc_html( $text )
            . '</span>';
    }

    public function shortcode_role_message(): string {
        if ( ! is_user_logged_in() ) return '';

        $user          = wp_get_current_user();
        $roles         = array_values( $user->roles );
        $role_messages = get_option( self::OPTION_ROLE_MESSAGES, [] );

        if ( isset( $roles[0], $role_messages[ $roles[0] ] ) ) {
            return esc_html( $role_messages[ $roles[0] ] );
        }
        return '';
    }
}

LangoGroups::get_instance();

endif;
