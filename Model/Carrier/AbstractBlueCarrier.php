<?php declare(strict_types=1);

namespace BlueExpress\Shipping\Model\Carrier;

use BlueExpress\Shipping\Model\RateQuoteCache;
use BlueExpress\Shipping\Model\Telemetry\ErrorCodes;
use BlueExpress\Shipping\Model\Telemetry\ErrorReporter;
use Magento\Directory\Model\RegionFactory;
use Magento\Quote\Model\Quote\Address\RateRequest;
use Magento\Shipping\Model\Carrier\AbstractCarrier;
use Magento\Shipping\Model\Carrier\CarrierInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Logica comun de los carriers Blue Express. Ante cualquier falla el carrier
 * simplemente no aparece (false), sin setError ni excepciones.
 */
abstract class AbstractBlueCarrier extends AbstractCarrier implements CarrierInterface
{
    const COUNTRY_CODE_PATH = 'general/country/default';

    /** serviceType => codigo de carrier */
    const SERVICE_CARRIERS = ['EX' => 'bxexpress', 'PY' => 'bxprioritario', 'MD' => 'bxsameday'];

    /** @var string */
    protected $_code;

    /** @var string EX|PY|MD */
    protected $serviceType;

    /** @var bool */
    protected $_isFixed = true;

    /** @var \Magento\Shipping\Model\Rate\ResultFactory */
    private $rateResultFactory;

    /** @var \Magento\Quote\Model\Quote\Address\RateResult\MethodFactory */
    private $rateMethodFactory;

    /** @var RateQuoteCache */
    private $rateQuoteCache;

    /** @var ErrorReporter */
    private $reporter;

    /** @var StoreManagerInterface */
    private $storeManager;

    /** @var RegionFactory */
    private $regionFactory;

    public function __construct(
        \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig,
        \Magento\Quote\Model\Quote\Address\RateResult\ErrorFactory $rateErrorFactory,
        \Psr\Log\LoggerInterface $logger,
        \Magento\Shipping\Model\Rate\ResultFactory $rateResultFactory,
        \Magento\Quote\Model\Quote\Address\RateResult\MethodFactory $rateMethodFactory,
        RateQuoteCache $rateQuoteCache,
        ErrorReporter $reporter,
        StoreManagerInterface $storeManager,
        RegionFactory $regionFactory,
        array $data = []
    ) {
        $this->rateResultFactory = $rateResultFactory;
        $this->rateMethodFactory = $rateMethodFactory;
        $this->rateQuoteCache = $rateQuoteCache;
        $this->reporter = $reporter;
        $this->storeManager = $storeManager;
        $this->regionFactory = $regionFactory;

        parent::__construct($scopeConfig, $rateErrorFactory, $logger, $data);
    }

    public function isTrackingAvailable()
    {
        return true;
    }

    public function isCityRequired()
    {
        return true;
    }

    public function isStateProvinceRequired()
    {
        return true;
    }

    /**
     * @param RateRequest $request
     * @return \Magento\Shipping\Model\Rate\Result|bool
     */
    public function collectRates(RateRequest $request)
    {
        try {
            return $this->quote($request);
        } catch (\Throwable $e) {
            $this->reporter->report(
                ErrorCodes::PHP_EXCEPTION,
                ['endpoint' => 'collectRates', 'carrier' => $this->_code, 'serviceType' => $this->serviceType],
                $e
            );
            return false;
        }
    }

    /**
     * @return array
     */
    public function getAllowedMethods()
    {
        return [$this->_code => $this->getConfigData('name')];
    }

    public function getCountryByWebsite(): string
    {
        return (string)$this->_scopeConfig->getValue(
            self::COUNTRY_CODE_PATH,
            ScopeInterface::SCOPE_WEBSITES
        );
    }

    /**
     * @param \Magento\Quote\Model\Quote\Item[] $productBx
     * @return array
     */
    public function getProductBx($productBx)
    {
        $itemProduct = [];

        foreach ($productBx as $_item) {
            if ($_item->getProductType() == 'configurable') {
                continue;
            }

            $_product = $_item->getProduct();

            if ($_item->getParentItem()) {
                $_item = $_item->getParentItem();
            }

            $blueAlto = $this->getValidDimension($_product, 'height');
            $blueLargo = $this->getValidDimension($_product, 'large');
            $blueAncho = $this->getValidDimension($_product, 'width');

            // Mapeo historico (largo=height, alto=large, peso entero): no corregir.
            $itemProduct[] = [
                'largo' => $blueAlto,
                'ancho' => $blueAncho,
                'alto' => $blueLargo,
                'pesoFisico' => (int)$_product->getWeight(),
                'cantidad' => $_item->getQty(),
            ];
        }

        return $itemProduct;
    }

    /**
     * @return \Magento\Shipping\Model\Rate\Result|bool
     */
    private function quote(RateRequest $request)
    {
        if (!$this->getConfigFlag('active')) {
            return false;
        }

        $originCity = trim((string)$this->_scopeConfig->getValue(
            'general/store_information/city',
            ScopeInterface::SCOPE_STORE
        ));
        $storeRegion = $this->_scopeConfig->getValue(
            'general/store_information/region_id',
            ScopeInterface::SCOPE_STORE
        );
        $originRegion = (string)$this->regionFactory->create()->load($storeRegion)->getCode();
        $destCity = trim((string)$request->getDestCity());
        $destRegion = (string)$this->regionFactory->create()->load($request->getDestRegionId())->getCode();

        // Es normal que el checkout dispare el calculo con datos aun incompletos: no es un error
        $itemProduct = $this->getProductBx($request->getAllItems());
        if ($originCity === '' || $originRegion === '' || $destCity === '' || $destRegion === '' || !$itemProduct) {
            $this->reporter->debug('incomplete rate request, carrier skipped', ['carrier' => $this->_code]);
            return false;
        }

        $baseUrl = $this->storeManager->getStore()->getBaseUrl(\Magento\Framework\UrlInterface::URL_TYPE_WEB);

        $rates = $this->rateQuoteCache->getRates([
            'origin' => ['city' => $originCity, 'regionCode' => $originRegion],
            'destination' => [
                'city' => $destCity,
                'regionCode' => $destRegion,
                'street' => $request->getDestStreet(),
            ],
            'country' => $this->getCountryByWebsite(),
            'domain' => $baseUrl,
            'serviceTypes' => $this->getActiveServiceTypes(),
            'bultos' => $itemProduct,
        ]);
        $rate = $this->findRate($rates);
        if ($rate === null) {
            return false;
        }

        /** @var \Magento\Quote\Model\Quote\Address\RateResult\Method $method */
        $method = $this->rateMethodFactory->create();
        $method->setCarrier($this->_code);
        $method->setMethod($this->_code);
        $method->setPrice((int)$rate['total']);
        $method->setCost((int)$rate['total']);
        $method->setMethodTitle($rate['methodTitle']);
        $method->setCarrierTitle($rate['carrierTitle']);

        /** @var \Magento\Shipping\Model\Rate\Result $result */
        $result = $this->rateResultFactory->create();
        $result->append($method);
        return $result;
    }

    private function findRate(array $rates): ?array
    {
        foreach ($rates as $rate) {
            if (is_array($rate)
                && ($rate['serviceType'] ?? null) === $this->serviceType
                && isset($rate['total'])
                && is_numeric($rate['total'])
                && (float)$rate['total'] != 0
            ) {
                return $rate + ['methodTitle' => '', 'carrierTitle' => ''];
            }
        }
        return null;
    }

    /**
     * @return string[]
     */
    private function getActiveServiceTypes(): array
    {
        $types = [];
        foreach (self::SERVICE_CARRIERS as $serviceType => $code) {
            if ($this->_scopeConfig->isSetFlag('carriers/' . $code . '/active', ScopeInterface::SCOPE_STORE)) {
                $types[] = $serviceType;
            }
        }
        return $types ?: [$this->serviceType];
    }
    /**
     * Obtiene y valida una dimension del producto (10 por defecto).
     *
     * @param object $_product
     * @param string $attribute height|large|width
     * @return float
     */
    private function getValidDimension($_product, $attribute)
    {
        $dimension = $_product->getResource()
            ->getAttributeRawValue($_product->getId(), $attribute, $_product->getStoreId());

        $dimension = floatval(str_replace(',', '.', (string)$dimension));

        if (empty($dimension) || $dimension == 0) {
            $dimension = 10;
        }

        return $dimension;
    }
}
