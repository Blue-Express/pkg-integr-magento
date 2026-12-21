<?php declare(strict_types=1);

namespace BlueExpress\Shipping\Model;

use BlueExpress\Shipping\Helper\Data as HelperBX;
use BlueExpress\Shipping\Model\Http\OrchestratorClient;
use BlueExpress\Shipping\Model\Telemetry\ErrorCodes;
use BlueExpress\Shipping\Model\Telemetry\ErrorReporter;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Psr\Log\LoggerInterface;

class Blueservice
{
    const INTEGRATOR_ENDPOINT = '/api/integrations/magento/v1';
    const WEBHOOK_ENDPOINT = '/api/integr/magento-wh/v1';
    const ORDER_CONNECT_TIMEOUT = 3;
    const ORDER_TIMEOUT = 10;

    /** @var string */
    protected $_bxapiKey;

    /** @var LoggerInterface */
    protected $logger;

    /** @var ClientInterface */
    protected $client;

    /** @var string */
    protected $urlBx;

    /** @var OrchestratorClient */
    private $orchestrator;

    /** @var ErrorReporter */
    private $reporter;

    public function __construct(
        HelperBX $helperBX,
        LoggerInterface $logger,
        OrchestratorClient $orchestrator,
        ErrorReporter $reporter,
        ?ClientInterface $client = null
    ) {
        $this->client = $client ?: new Client();
        $this->logger = $logger;
        $this->orchestrator = $orchestrator;
        $this->reporter = $reporter;
        $this->_bxapiKey = (string)$helperBX->getBxapiKey();
        $this->urlBx = (string)$helperBX->getUrlBx();
    }

    /**
     * Envio de la orden (endpoint integrador). Nunca lanza.
     *
     * @param mixed $datosParams
     * @return string Body de la respuesta o '' si falla
     */
    public function getBXOrder($datosParams)
    {
        return $this->postOrder(self::INTEGRATOR_ENDPOINT, $datosParams);
    }

    /**
     * Envio de la orden (webhook). Nunca lanza.
     *
     * @param mixed $datosParams
     * @return string Body de la respuesta o '' si falla
     */
    public function getBXNewOrder($datosParams)
    {
        return $this->postOrder(self::WEBHOOK_ENDPOINT, $datosParams);
    }

    /**
     * Cotizacion via orquestador (1 request para los 3 carriers). El backend resuelve geo y titulos.
     *
     * @param array $shippingParams {origin,destination,country,domain,serviceTypes,bultos,cartTotal?}
     * @return array[] Lista de rates; vacia si falla
     */
    public function getBXCosto($shippingParams)
    {
        $result = $this->orchestrator->pricing((array)$shippingParams);
        return $result['rates'];
    }

    /**
     * Comuna via orquestador (solo para la orden).
     *
     * @param array $shippingCity {address,type,shop,regionCode,agencyId}
     * @return array {districtCode,regionCode,pickup,pickupInfo} o [] si falla
     */
    public function getGeolocation($shippingCity)
    {
        return $this->orchestrator->geo((array)$shippingCity);
    }

    private function postOrder(string $endpoint, $datosParams): string
    {
        $ctx = [
            'endpoint' => $endpoint,
            'orderId' => is_array($datosParams) ? ($datosParams['orderId'] ?? null) : null,
            'incrementId' => is_array($datosParams) ? ($datosParams['incrementId'] ?? null) : null,
        ];
        try {
            $response = $this->client->request('POST', "{$this->urlBx}{$endpoint}", [
                'headers' => [
                    'Content-Type' => 'application/json',
                    'apikey' => $this->_bxapiKey,
                ],
                'body' => json_encode($datosParams),
                'http_errors' => false,
                'connect_timeout' => self::ORDER_CONNECT_TIMEOUT,
                'timeout' => self::ORDER_TIMEOUT,
            ]);
            $status = (int)$response->getStatusCode();
            if ($status < 200 || $status >= 300) {
                $this->reporter->report(ErrorCodes::ORDER_WEBHOOK_FAILED, $ctx + ['httpStatus' => $status]);
                return '';
            }
            return (string)$response->getBody();
        } catch (\Throwable $e) {
            $this->reporter->report(ErrorCodes::ORDER_WEBHOOK_FAILED, $ctx, $e);
            return '';
        }
    }
    public function eliminarAcentos($cadena)
    {

        //Reemplazamos la A y a
        $cadena = str_replace(
            array('Á', 'À', 'Â', 'Ä', 'á', 'à', 'ä', 'â', 'ª','É', 'È', 'Ê', 'Ë', 'é', 'è', 'ë', 'ê','Í', 'Ì', 'Ï', 'Î', 'í', 'ì', 'ï', 'î','Ó', 'Ò', 'Ö', 'Ô', 'ó', 'ò', 'ö', 'ô','Ú', 'Ù', 'Û', 'Ü', 'ú', 'ù', 'ü', 'û','Ñ', 'ñ', 'Ç', 'ç'),
            array('A', 'A', 'A', 'A', 'a', 'a', 'a', 'a', 'a','E', 'E', 'E', 'E', 'e', 'e', 'e', 'e','I', 'I', 'I', 'I', 'i', 'i', 'i', 'i','O', 'O', 'O', 'O', 'o', 'o', 'o', 'o','U', 'U', 'U', 'U', 'u', 'u', 'u', 'u','N', 'n', 'C', 'c'),
            $cadena
        );
        return $cadena;
    }
}