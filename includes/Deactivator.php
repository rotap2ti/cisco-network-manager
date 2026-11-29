<?php
/**
 * Desativação: encerra todas as sessões SSH vivas (workers) e remove os agendamentos.
 * Os dados (equipamentos, logs, chave) são preservados; a remoção é feita só em uninstall.php.
 */

namespace CiscoNM;

use CiscoNM\Services\SessionManager;

final class Deactivator
{
    public static function deactivate()
    {
        try {
            SessionManager::closeAll('plugin_deactivated');
        } catch (\Throwable $e) {
            // Mesmo com erro, os agendamentos precisam sair.
        }
        Plugin::clearEvents();
    }
}
