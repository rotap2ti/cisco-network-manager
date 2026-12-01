<?php
/**
 * Esquema do banco (dbDelta). Datas em UTC (GMT).
 */

namespace CiscoNM\Database;

final class Schema
{
    const DB_VERSION = '1.3.0';
    const OPTION     = 'cnm_db_version';

    public static function table($name)
    {
        global $wpdb;
        return $wpdb->prefix . 'cisco_' . $name;
    }

    public static function tables()
    {
        return ['routers', 'sessions', 'logs', 'command_audit', 'monitoring', 'favorites'];
    }

    public static function install()
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();

        $routers = self::table('routers');
        $sessions = self::table('sessions');
        $logs = self::table('logs');
        $commandAudit = self::table('command_audit');
        $monitoring = self::table('monitoring');
        $favorites = self::table('favorites');

        dbDelta("CREATE TABLE {$routers} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(100) NOT NULL,
  hostname varchar(100) NOT NULL DEFAULT '',
  ip_address varchar(191) NOT NULL,
  port smallint(5) unsigned NOT NULL DEFAULT 22,
  vendor varchar(30) NOT NULL DEFAULT 'Cisco',
  username varchar(100) NOT NULL,
  auth_type varchar(10) NOT NULL DEFAULT 'password',
  password_encrypted text NULL,
  private_key_encrypted mediumtext NULL,
  enable_password_encrypted text NULL,
  device_type varchar(30) NOT NULL DEFAULT 'ios',
  model varchar(100) NOT NULL DEFAULT '',
  operating_system varchar(30) NOT NULL DEFAULT 'IOS',
  ssh_compat varchar(10) NOT NULL DEFAULT 'auto',
  host_fingerprint varchar(64) NOT NULL DEFAULT '',
  status varchar(10) NOT NULL DEFAULT 'active',
  monitor_enabled tinyint(1) NOT NULL DEFAULT 1,
  last_check_at datetime NULL,
  last_check_ok tinyint(1) NULL,
  notes text NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY status (status),
  KEY ip_address (ip_address)
) {$charset};");

        dbDelta("CREATE TABLE {$commandAudit} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  router_id bigint(20) unsigned NOT NULL DEFAULT 0,
  router_hostname varchar(100) NOT NULL DEFAULT '',
  router_ip varchar(191) NOT NULL DEFAULT '',
  router_vendor varchar(30) NOT NULL DEFAULT '',
  session_id bigint(20) unsigned NULL,
  source_log_id bigint(20) unsigned NULL,
  command text NOT NULL,
  event_type varchar(12) NOT NULL DEFAULT 'result',
  category varchar(20) NOT NULL DEFAULT '',
  protocol varchar(12) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'ok',
  severity varchar(12) NOT NULL DEFAULT 'info',
  execution_time int(10) unsigned NULL,
  return_code varchar(40) NOT NULL DEFAULT '',
  error_message varchar(255) NOT NULL DEFAULT '',
  result_summary varchar(255) NOT NULL DEFAULT '',
  client_ip varchar(45) NOT NULL DEFAULT '',
  chain_prev char(64) NOT NULL DEFAULT '',
  chain_hash char(64) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY user_created (user_id,created_at),
  KEY router_created (router_id,created_at),
  KEY session_created (session_id,created_at),
  UNIQUE KEY source_log_id (source_log_id),
  KEY status_created (status,created_at),
  KEY created_at (created_at)
) {$charset};");

        dbDelta("CREATE TABLE {$sessions} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  session_token_hash char(64) NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  router_id bigint(20) unsigned NOT NULL,
  session_status varchar(20) NOT NULL DEFAULT 'starting',
  process_id int(10) unsigned NULL,
  client_ip varchar(45) NOT NULL DEFAULT '',
  end_reason varchar(40) NULL,
  started_at datetime NOT NULL,
  last_activity datetime NOT NULL,
  ended_at datetime NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY token_hash (session_token_hash),
  KEY user_status (user_id,session_status),
  KEY router_status (router_id,session_status),
  KEY status_activity (session_status,last_activity)
) {$charset};");

        dbDelta("CREATE TABLE {$logs} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  router_id bigint(20) unsigned NOT NULL DEFAULT 0,
  router_hostname varchar(100) NOT NULL DEFAULT '',
  router_ip varchar(191) NOT NULL DEFAULT '',
  router_vendor varchar(30) NOT NULL DEFAULT '',
  session_id bigint(20) unsigned NULL,
  operation varchar(40) NOT NULL,
  command text NULL,
  status varchar(20) NOT NULL DEFAULT 'ok',
  execution_time int(10) unsigned NULL,
  result_summary varchar(255) NOT NULL DEFAULT '',
  client_ip varchar(45) NOT NULL DEFAULT '',
  protocol varchar(12) NOT NULL DEFAULT '',
  severity varchar(12) NOT NULL DEFAULT 'info',
  return_code varchar(40) NOT NULL DEFAULT '',
  error_message varchar(255) NOT NULL DEFAULT '',
  chain_prev char(64) NOT NULL DEFAULT '',
  chain_hash char(64) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY router_created (router_id,created_at),
  KEY user_created (user_id,created_at),
  KEY operation_status (operation,status,created_at),
  KEY created_at (created_at),
  KEY session_created (session_id,created_at),
  KEY severity_created (severity,created_at)
) {$charset};");

        dbDelta("CREATE TABLE {$monitoring} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  router_id bigint(20) unsigned NOT NULL,
  cpu_usage decimal(5,2) NULL,
  memory_usage decimal(5,2) NULL,
  uptime bigint(20) unsigned NULL,
  interfaces_status text NULL,
  collected_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY router_collected (router_id,collected_at),
  KEY collected_at (collected_at)
) {$charset};");

        dbDelta("CREATE TABLE {$favorites} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  name varchar(100) NOT NULL,
  command text NOT NULL,
  description varchar(255) NOT NULL DEFAULT '',
  device_type varchar(30) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY user_id (user_id)
) {$charset};");

        // Favorito padrão de VLAN é específico para switches; migra apenas a linha original ainda sem tipo.
        $wpdb->update($favorites, ['device_type' => 'switch'], [
            'user_id' => 0, 'name' => 'VLANs', 'command' => 'show vlan brief', 'description' => 'VLANs (switches)', 'device_type' => '',
        ]);

        LogRepository::backfillChain();
        CommandAuditRepository::migrateLegacyCommands();

        update_option(self::OPTION, self::DB_VERSION, false);
    }

    public static function maybeUpgrade()
    {
        if (get_option(self::OPTION) !== self::DB_VERSION) {
            self::install();
        }
    }

    public static function drop()
    {
        global $wpdb;
        foreach (self::tables() as $t) {
            $wpdb->query('DROP TABLE IF EXISTS ' . self::table($t)); // phpcs:ignore WordPress.DB.PreparedSQL
        }
        delete_option(self::OPTION);
        delete_option('cnm_command_audit_migrated');
    }

    /** Data/hora atual em UTC no formato do MySQL. */
    public static function now()
    {
        return gmdate('Y-m-d H:i:s');
    }
}
