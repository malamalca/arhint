<?php
declare(strict_types=1);

namespace App\Lib;

use RuntimeException;
use Throwable;
use Zend_Mail_Protocol_Imap;

final class UserImap
{
    /** Run a mailbox operation with the user's imap_open URL and always release the connection. */
    public static function run(string $url, string $username, string $password, callable $operation): mixed
    {
        if (!preg_match('/^\{([^}:\/]+)(?::(\d+))?([^}]*)\}(.*)$/', $url, $m)) {
            throw new RuntimeException('Invalid IMAP url.');
        }
        $flags = array_filter(explode('/', strtolower($m[3])));
        $ssl = in_array('ssl', $flags, true) ? 'SSL' : (in_array('tls', $flags, true) ? 'TLS' : false);
        $options = ['timeout' => 30];
        if (in_array('novalidate-cert', $flags, true)) {
            $options['context'] = ['ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true,
            ]];
        }

        // Zend Framework 1 loads its own classes with require_once relative to the include path.
        $zendPath = ROOT . DS . 'vendor' . DS . 'zendframework' . DS . 'zendframework1' . DS . 'library';
        if (!in_array($zendPath, explode(PATH_SEPARATOR, (string)get_include_path()), true)) {
            set_include_path($zendPath . PATH_SEPARATOR . get_include_path());
        }

        $protocol = new Zend_Mail_Protocol_Imap('', null, false, $options);
        try {
            $protocol->connect($m[1], $m[2] !== '' ? (int)$m[2] : null, $ssl);
            if (!$protocol->login($username, $password)) {
                throw new RuntimeException('IMAP login failed.');
            }

            return $operation($protocol, $m[4] !== '' ? $m[4] : 'INBOX');
        } finally {
            try {
                $protocol->logout();
            } catch (Throwable) {
            }
        }
    }
}
