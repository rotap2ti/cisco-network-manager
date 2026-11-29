<?php

namespace CiscoNM\Ssh;

/**
 * Erro de conexão/autenticação SSH com um código de motivo estável.
 *
 * Motivos: extension_missing, unreachable, connect_failed, host_key_unknown,
 * host_key_mismatch, auth_failed, key_invalid, shell_failed, timeout, closed.
 */
class SshException extends \RuntimeException
{
    /** @var string */
    private $reason;
    /** @var string */
    private $fingerprint;

    public function __construct($message, $reason = 'connect_failed', $fingerprint = '')
    {
        parent::__construct($message);
        $this->reason      = $reason;
        $this->fingerprint = $fingerprint;
    }

    public function reason()
    {
        return $this->reason;
    }

    /** Fingerprint (SHA1, hex maiúsculo) apresentado pelo equipamento, quando conhecido. */
    public function fingerprint()
    {
        return $this->fingerprint;
    }
}
