<?php
/**
 * @var int   $watchdogHistoryRetention
 * @var array $watchdogHistoryRecords
 * @var array $watchdogHistoryDownloads
 */
defined('ABSPATH') || exit;

$watchdogHistoryFormat = sprintf('%s %s', get_option('date_format', 'Y-m-d'), get_option('time_format', 'H:i'));
?>

<?php if (empty($watchdogHistoryRecords)) : ?>
    <p class="wp-watchdog-card__description"><?php esc_html_e('No scans have been recorded yet. Run a scan to populate your history.', 'site-add-on-watchdog'); ?></p>
<?php else : ?>
    <p class="wp-watchdog-card__description">
        <?php
        printf(
            /* translators: 1: number of scans shown, 2: number of scans that are kept. */
            esc_html(_n(
                'Showing %1$s recent scan. Watchdog keeps up to %2$s.',
                'Showing %1$s recent scans. Watchdog keeps up to %2$s.',
                count($watchdogHistoryRecords),
                'site-add-on-watchdog'
            )),
            esc_html(number_format_i18n(count($watchdogHistoryRecords))),
            esc_html(number_format_i18n($watchdogHistoryRetention))
        );
        ?>
    </p>
    <ul class="wp-watchdog-history">
        <?php foreach ($watchdogHistoryRecords as $watchdogRecord) : ?>
            <?php
            $watchdogDownloads = $watchdogHistoryDownloads[$watchdogRecord['run_at']] ?? [];
            $watchdogRecordRiskCount = (int) $watchdogRecord['risk_count'];
            ?>
            <li class="wp-watchdog-history__item">
                <span class="wp-watchdog-history__date">
                    <span class="dashicons dashicons-backup" aria-hidden="true"></span>
                    <?php echo esc_html(wp_date($watchdogHistoryFormat, $watchdogRecord['run_at'])); ?>
                </span>
                <span class="wp-watchdog-badge <?php echo $watchdogRecordRiskCount > 0 ? 'wp-watchdog-badge--warn' : 'wp-watchdog-badge--ok'; ?>">
                    <?php
                    printf(
                        /* translators: %s: number of risks. */
                        esc_html(_n('%s risk', '%s risks', $watchdogRecordRiskCount, 'site-add-on-watchdog')),
                        esc_html(number_format_i18n($watchdogRecordRiskCount))
                    );
                    ?>
                </span>
                <span class="wp-watchdog-history__downloads">
                    <?php if (! empty($watchdogDownloads['json'])) : ?>
                        <a class="button button-small" href="<?php echo esc_url($watchdogDownloads['json']); ?>"><?php esc_html_e('Download JSON', 'site-add-on-watchdog'); ?></a>
                    <?php endif; ?>
                    <?php if (! empty($watchdogDownloads['csv'])) : ?>
                        <a class="button button-small" href="<?php echo esc_url($watchdogDownloads['csv']); ?>"><?php esc_html_e('Download CSV', 'site-add-on-watchdog'); ?></a>
                    <?php endif; ?>
                </span>
                <?php if ($watchdogRecordRiskCount > 0) : ?>
                    <details class="wp-watchdog-history__details">
                        <summary><?php esc_html_e('Show plugins', 'site-add-on-watchdog'); ?></summary>
                        <ul>
                            <?php foreach ($watchdogRecord['risks'] as $watchdogRecordRisk) : ?>
                                <li>
                                    <strong><?php echo esc_html($watchdogRecordRisk['plugin_name']); ?></strong>
                                    <?php echo esc_html($watchdogRecordRisk['local_version']); ?>
                                    <?php if ($watchdogRecordRisk['remote_version'] !== null) : ?>
                                        <span aria-hidden="true">&rarr;</span>
                                        <span class="screen-reader-text"><?php esc_html_e('available version:', 'site-add-on-watchdog'); ?></span>
                                        <?php echo esc_html($watchdogRecordRisk['remote_version']); ?>
                                    <?php endif; ?>
                                    <span class="wp-watchdog-history__reasons"><?php echo esc_html(implode(' ', $watchdogRecordRisk['reasons'])); ?></span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </details>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
