<?php
/**
 * Ativação: tabelas, capacidades, chave de criptografia (fora do banco), favoritos padrão e agendamentos.
 * Não derruba a ativação por requisitos ausentes (ssh2, CLI): a tela de Requisitos explica o que falta.
 */

namespace CiscoNM;

use CiscoNM\Database\FavoriteRepository;
use CiscoNM\Database\Schema;
use CiscoNM\Support\Capabilities;
use CiscoNM\Support\Crypto;
use CiscoNM\Support\Requirements;
use CiscoNM\Support\Runtime;

final class Activator
{
    public static function activate($networkWide = false)
    {
        Schema::install();
        Capabilities::install();

        if (Crypto::available()) {
            try {
                if (!Crypto::ensureKey()) {
                    throw new \RuntimeException('Não foi possível criar a chave de criptografia. Verifique as permissões de escrita de wp-content/cnm-secrets ou defina CNM_ENCRYPTION_KEY no wp-config.php.');
                }
            } catch (\Throwable $e) {
                set_transient('cnm_activation_error', $e->getMessage(), HOUR_IN_SECONDS);
            }
        }
        try {
            Runtime::dir();
        } catch (\Throwable $e) {
            set_transient('cnm_activation_error', $e->getMessage(), HOUR_IN_SECONDS);
        }

        FavoriteRepository::seedDefaults();
        Requirements::clearCache();
        Plugin::scheduleEvents(true);
        update_option('cnm_activated_at', time(), false);
    }
}
