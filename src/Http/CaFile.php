<?php
declare(strict_types=1);

namespace CakeDC\Mcp\Http;

/**
 * The certificate authorities of the requests the plugin sends: `curl.cainfo` of php.ini when it is set, as in
 * CakePHP 5. The adapters of CakePHP 4 always take the bundle of Composer, so a server with a certificate of a
 * private authority would never be trusted.
 *
 * @internal
 */
final class CaFile
{
    /**
     * @return array{ssl_cafile?: string} Options for `Cake\Http\Client`; none leaves Composer's bundle.
     */
    public static function options(): array
    {
        $file = (string)ini_get('curl.cainfo');

        return $file === '' ? [] : ['ssl_cafile' => $file];
    }
}
