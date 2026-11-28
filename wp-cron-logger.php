<?php
/**
 * Plugin Name:       WP Cron Logger
 * Plugin URI:        https://github.com/Azanumer/wp-cron-logger
 * Description:       Logs every WP-Cron execution — hook, scheduled time, duration, peak memory — so you can see which cron jobs run, which are slow, and which never finish. Tools → Cron Log.
 * Version:           1.0.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Azanumer
 * Author URI:        https://github.com/Azanumer
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wp-cron-logger
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'WCL_VERSION', '1.0.0' );
define( 'WCL_OPTION', 'wcl_settings' );
define( 'WCL_TABLE', 'wcl_runs' );

/**
 * Default settings.
 *
 * @return array
 */
function wcl_default_settings() {
    return array(
        'retention_days' => 30,
        'per_page'       => 50,
    );
}

/**
 * Get the merged settings array.
 *
 * @return array
 */
function wcl_get_settings() {
    $settings = get_option( WCL_OPTION, array() );
    if ( ! is_array( $settings ) ) {
        $settings = array();
    }

    return array_merge( wcl_default_settings(), $settings );
}

/**
 * Full table name.
 *
 * @return string
 */
function wcl_table_name() {
    global $wpdb;

    return $wpdb->prefix . WCL_TABLE;
}

/**
 * Create the runs table.
 *
 * @return void
 */
function wcl_create_table() {
    global $wpdb;

    $table   = wcl_table_name();
    $charset = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE {$table} (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        hook varchar(191) NOT NULL,
        args_hash char(32) NOT NULL DEFAULT '',
        scheduled_at datetime NOT NULL,
        started_at datetime NOT NULL,
        duration_ms int(11) unsigned DEFAULT NULL,
        memory_mb decimal(10,2) DEFAULT NULL,
        status varchar(20) NOT NULL DEFAULT 'started',
        PRIMARY KEY  (id),
        KEY hook (hook),
        KEY started_at (started_at)
    ) {$charset};";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta( $sql );
}

/**
 * Plugin activation: create the table and schedule daily cleanup.
 *
 * @return void
 */
function wcl_activate() {
    wcl_create_table();

    if ( ! wp_next_scheduled( 'wcl_daily_cleanup' ) ) {
        wp_schedule_event( time(), 'daily', 'wcl_daily_cleanup' );
    }
}
register_activation_hook( __FILE__, 'wcl_activate' );

/**
 * Plugin deactivation: stop the cleanup cron.
 *
 * @return void
 */
function wcl_deactivate() {
    wp_clear_scheduled_hook( 'wcl_daily_cleanup' );
}
register_deactivation_hook( __FILE__, 'wcl_deactivate' );

/**
 * Map of scheduled cron hook names to their next event (timestamp + args).
 *
 * @return array hook => array( timestamp, args )
 */
function wcl_scheduled_hooks() {
    $crons = _get_cron_array();
    if ( ! is_array( $crons ) ) {
        return array();
    }

    $hooks = array();
    foreach ( $crons as $timestamp => $cronhooks ) {
        foreach ( $cronhooks as $hook => $events ) {
            foreach ( $events as $event ) {
                if ( ! isset( $hooks[ $hook ] ) ) {
                    $hooks[ $hook ] = array(
                        'timestamp' => (int) $timestamp,
                        'args'      => isset( $event['args'] ) ? $event['args'] : array(),
                    );
                }
            }
        }
    }

    return $hooks;
}

/**
 * Insert a run row for a cron hook that just started.
 *
 * @param string $hook      Hook name.
 * @param array  $scheduled Scheduled event data (timestamp, args).
 * @return int Inserted row ID, 0 on failure.
 */
function wcl_log_start( $hook, $scheduled ) {
    global $wpdb;

    $args_hash = md5( wp_json_encode( $scheduled['args'] ) );

    $inserted = $wpdb->insert(
        wcl_table_name(),
        array(
            'hook'         => $hook,
            'args_hash'    => $args_hash,
            'scheduled_at' => gmdate( 'Y-m-d H:i:s', $scheduled['timestamp'] ),
            'started_at'   => current_time( 'mysql', 1 ),
            'status'       => 'started',
        ),
        array( '%s', '%s', '%s', '%s', '%s' )
    );

    return $inserted ? (int) $wpdb->insert_id : 0;
}

/**
 * Mark a run as completed with its duration and peak memory.
 *
 * @param int   $run_id    Run row ID.
 * @param float $started_at microtime(true) when the hook started.
 * @return void
 */
function wcl_log_finish( $run_id, $started_at ) {
    global $wpdb;

    if ( 0 === $run_id ) {
        return;
    }

    $wpdb->update(
        wcl_table_name(),
        array(
            'duration_ms' => (int) round( ( microtime( true ) - $started_at ) * 1000 ),
            'memory_mb'   => round( memory_get_peak_usage( true ) / 1048576, 2 ),
            'status'      => 'completed',
        ),
        array( 'id' => $run_id ),
        array( '%d', '%f', '%s' ),
        array( '%d' )
    );
}

/**
 * Finish the currently pending run, if any. Idempotent.
 *
 * @return void
 */
function wcl_finish_pending() {
    if ( ! isset( $GLOBALS['wcl_pending'] ) || ! is_array( $GLOBALS['wcl_pending'] ) ) {
        return;
    }

    $pending = $GLOBALS['wcl_pending'];
    $GLOBALS['wcl_pending'] = null;

    wcl_log_finish( $pending['id'], $pending['started'] );
}

/**
 * Track every action during a wp-cron.php request. When a scheduled cron
 * hook fires, finish the previous run and start a new one for this hook.
 *
 * Durations are measured hook-start to next-hook-start (or request end),
 * which is exact in the normal case — cron hooks run one after another.
 *
 * @param string $hook Action name.
 * @return void
 */
function wcl_track_action( $hook ) {
    // The request itself is ending; finish the last run.
    if ( 'shutdown' === $hook ) {
        wcl_finish_pending();
        return;
    }

    static $scheduled = null;
    if ( null === $scheduled ) {
        $scheduled = wcl_scheduled_hooks();
    }

    if ( ! isset( $scheduled[ $hook ] ) ) {
        return;
    }

    wcl_finish_pending();

    $run_id = wcl_log_start( $hook, $scheduled[ $hook ] );

    $GLOBALS['wcl_pending'] = array(
        'id'      => $run_id,
        'started' => microtime( true ),
    );
}

// Only track during real wp-cron.php requests — DOING_CRON is defined
// in wp-cron.php before plugins load, so this gate is reliable.
if ( defined( 'DOING_CRON' ) && DOING_CRON ) {
    add_action( 'all', 'wcl_track_action', 0 );
    add_action( 'shutdown', 'wcl_finish_pending', 0 );
}

/**
 * Daily cleanup: delete runs older than the retention window.
 *
 * @return void
 */
function wcl_daily_cleanup() {
    global $wpdb;

    $settings = wcl_get_settings();
    $days     = max( 1, (int) $settings['retention_days'] );

    $wpdb->query(
        $wpdb->prepare(
            "DELETE FROM " . wcl_table_name() . " WHERE started_at < %s",
            gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS )
        )
    );
}
add_action( 'wcl_daily_cleanup', 'wcl_daily_cleanup' );

/**
 * Tools → Cron Log page.
 *
 * @return void
 */
function wcl_log_page() {
    global $wpdb;

    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'wp-cron-logger' ) );
    }

    $settings = wcl_get_settings();

    // Clear all logs.
    if ( isset( $_POST['wcl_clear'] ) ) {
        check_admin_referer( 'wcl_clear_logs' );
        $wpdb->query( 'TRUNCATE TABLE ' . wcl_table_name() );
        echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Cron log cleared.', 'wp-cron-logger' ) . '</p></div>';
    }

    // Save retention setting.
    if ( isset( $_POST['wcl_save'] ) ) {
        check_admin_referer( 'wcl_save_settings' );
        $settings['retention_days'] = max( 1, (int) $_POST['wcl_retention_days'] );
        update_option( WCL_OPTION, $settings );
        echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'wp-cron-logger' ) . '</p></div>';
    }

    $status_filter = isset( $_GET['wcl_status'] ) ? sanitize_key( wp_unslash( $_GET['wcl_status'] ) ) : 'all';
    if ( ! in_array( $status_filter, array( 'all', 'completed', 'started' ), true ) ) {
        $status_filter = 'all';
    }

    $per_page = max( 10, (int) $settings['per_page'] );
    $page     = max( 1, isset( $_GET['wcl_page'] ) ? (int) $_GET['wcl_page'] : 1 );
    $offset   = ( $page - 1 ) * $per_page;

    $where = '';
    if ( 'all' !== $status_filter ) {
        $where = $wpdb->prepare( ' WHERE status = %s', $status_filter );
    }

    $total = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . wcl_table_name() . $where );
    $runs  = $wpdb->get_results(
        $wpdb->prepare(
            'SELECT * FROM ' . wcl_table_name() . $where . ' ORDER BY started_at DESC LIMIT %d OFFSET %d',
            $per_page,
            $offset
        )
    );
    $pages = max( 1, (int) ceil( $total / $per_page ) );

    $base_url = admin_url( 'tools.php?page=wp-cron-logger' );
    ?>
    <div class="wrap">
        <h1><?php esc_html_e( 'Cron Log', 'wp-cron-logger' ); ?></h1>
        <p>
            <?php esc_html_e( 'Every WP-Cron execution on this site. A run stuck on "started" never reached the end of the request — the hook died, timed out, or the process was killed.', 'wp-cron-logger' ); ?>
            <?php esc_html_e( 'Durations are measured hook-start to next-hook-start (or request end).', 'wp-cron-logger' ); ?>
        </p>
        <p>
            <a href="<?php echo esc_url( add_query_arg( 'wcl_status', 'all', $base_url ) ); ?>"><?php esc_html_e( 'All', 'wp-cron-logger' ); ?></a> |
            <a href="<?php echo esc_url( add_query_arg( 'wcl_status', 'completed', $base_url ) ); ?>"><?php esc_html_e( 'Completed', 'wp-cron-logger' ); ?></a> |
            <a href="<?php echo esc_url( add_query_arg( 'wcl_status', 'started', $base_url ) ); ?>"><?php esc_html_e( 'Never finished', 'wp-cron-logger' ); ?></a>
            &nbsp;—&nbsp;<?php echo esc_html( sprintf( __( '%d runs', 'wp-cron-logger' ), $total ) ); ?>
        </p>
        <table class="widefat striped">
            <thead>
                <tr>
                    <th><?php esc_html_e( 'Hook', 'wp-cron-logger' ); ?></th>
                    <th><?php esc_html_e( 'Scheduled for', 'wp-cron-logger' ); ?></th>
                    <th><?php esc_html_e( 'Started (UTC)', 'wp-cron-logger' ); ?></th>
                    <th><?php esc_html_e( 'Duration', 'wp-cron-logger' ); ?></th>
                    <th><?php esc_html_e( 'Peak memory', 'wp-cron-logger' ); ?></th>
                    <th><?php esc_html_e( 'Status', 'wp-cron-logger' ); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if ( empty( $runs ) ) : ?>
                    <tr><td colspan="6"><?php esc_html_e( 'No cron runs logged yet. Runs appear here after wp-cron.php executes a scheduled event.', 'wp-cron-logger' ); ?></td></tr>
                <?php else : ?>
                    <?php foreach ( $runs as $run ) : ?>
                        <tr>
                            <td><code><?php echo esc_html( $run->hook ); ?></code></td>
                            <td><?php echo esc_html( $run->scheduled_at ); ?></td>
                            <td><?php echo esc_html( $run->started_at ); ?></td>
                            <td><?php echo null === $run->duration_ms ? '&mdash;' : esc_html( number_format_i18n( (int) $run->duration_ms ) . ' ms' ); ?></td>
                            <td><?php echo null === $run->memory_mb ? '&mdash;' : esc_html( number_format_i18n( (float) $run->memory_mb, 2 ) . ' MB' ); ?></td>
                            <td><?php echo 'completed' === $run->status ? esc_html__( 'Completed', 'wp-cron-logger' ) : esc_html__( 'Never finished', 'wp-cron-logger' ); ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
        <?php if ( 1 < $pages ) : ?>
            <p>
                <?php for ( $i = 1; $i <= $pages; $i++ ) : ?>
                    <?php if ( $i === $page ) : ?>
                        <strong><?php echo esc_html( $i ); ?></strong>
                    <?php else : ?>
                        <a href="<?php echo esc_url( add_query_arg( array( 'wcl_status' => $status_filter, 'wcl_page' => $i ), $base_url ) ); ?>"><?php echo esc_html( $i ); ?></a>
                    <?php endif; ?>
                    <?php echo ' '; ?>
                <?php endfor; ?>
            </p>
        <?php endif; ?>
        <hr />
        <form method="post" action="">
            <?php wp_nonce_field( 'wcl_save_settings' ); ?>
            <label for="wcl-retention-days"><?php esc_html_e( 'Keep runs for (days)', 'wp-cron-logger' ); ?></label>
            <input type="number" id="wcl-retention-days" name="wcl_retention_days" value="<?php echo esc_attr( $settings['retention_days'] ); ?>" min="1" max="365" />
            <?php submit_button( __( 'Save Settings', 'wp-cron-logger' ), 'secondary', 'wcl_save', false ); ?>
        </form>
        <form method="post" action="" onsubmit="return confirm('<?php echo esc_js( __( 'Delete all logged cron runs?', 'wp-cron-logger' ) ); ?>');">
            <?php wp_nonce_field( 'wcl_clear_logs' ); ?>
            <?php submit_button( __( 'Clear Log', 'wp-cron-logger' ), 'delete', 'wcl_clear', false ); ?>
        </form>
    </div>
    <?php
}

/**
 * Register the Tools page.
 *
 * @return void
 */
function wcl_register_log_page() {
    add_management_page(
        __( 'Cron Log', 'wp-cron-logger' ),
        __( 'Cron Log', 'wp-cron-logger' ),
        'manage_options',
        'wp-cron-logger',
        'wcl_log_page'
    );
}
add_action( 'admin_menu', 'wcl_register_log_page' );
