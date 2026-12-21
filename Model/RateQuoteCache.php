<?php declare(strict_types=1);

namespace BlueExpress\Shipping\Model;

/**
 * Memo EN MEMORIA por request PHP (singleton DI): los 3 carriers comparten una
 * sola llamada de pricing. Sin cache persistente.
 */
class RateQuoteCache
{
    /** @var Blueservice */
    private $blueservice;

    /** @var array<string,array> */
    private $rates = [];

    public function __construct(Blueservice $blueservice)
    {
        $this->blueservice = $blueservice;
    }

    /**
     * @param array $payload payload completo de /v1/pricing (la clave es su hash)
     * @return array[] Lista de rates (vacia si falla)
     */
    public function getRates(array $payload): array
    {
        $key = sha1((string)json_encode($payload));
        if (!isset($this->rates[$key])) {
            $this->rates[$key] = $this->blueservice->getBXCosto($payload);
        }
        return $this->rates[$key];
    }
}
