<?php
// Stubs minimos de Magento para correr los tests sin un proyecto Magento completo.

namespace Magento\Framework\App {
    interface ProductMetadataInterface
    {
        public function getVersion();
    }
}

namespace Magento\Framework\App\Helper {
    abstract class AbstractHelper
    {
    }
}

namespace Magento\Framework\App\Config {
    interface ScopeConfigInterface
    {
        public function getValue($path, $scopeType = 'default', $scopeCode = null);
        public function isSetFlag($path, $scopeType = 'default', $scopeCode = null);
    }
}

namespace Magento\Framework {
    interface UrlInterface
    {
        const URL_TYPE_WEB = 'web';
    }
}

namespace Magento\Store\Model {
    interface ScopeInterface
    {
        const SCOPE_STORE = 'store';
        const SCOPE_WEBSITES = 'websites';
    }

    interface StoreManagerInterface
    {
        public function getStore($storeId = null);
    }
}

namespace Magento\Directory\Model {
    class RegionFactory
    {
        public function create()
        {
            return new Region();
        }
    }

    class Region
    {
        public static $codes = [];
        private $code;

        public function load($id)
        {
            $this->code = self::$codes[$id] ?? null;
            return $this;
        }

        public function getCode()
        {
            return $this->code;
        }
    }
}

namespace Magento\Quote\Model\Quote\Address {
    class RateRequest
    {
        private $data;

        public function __construct(array $data = [])
        {
            $this->data = $data;
        }

        public function __call($name, $args)
        {
            return $this->data[lcfirst(substr($name, 3))] ?? null;
        }
    }
}

namespace Magento\Quote\Model\Quote\Address\RateResult {
    class Method
    {
        public $data = [];

        public function __call($name, $args)
        {
            $this->data[lcfirst(substr($name, 3))] = $args[0] ?? null;
            return $this;
        }
    }

    class MethodFactory
    {
        public function create()
        {
            return new Method();
        }
    }

    class ErrorFactory
    {
        public function create()
        {
            return new \stdClass();
        }
    }
}

namespace Magento\Shipping\Model\Rate {
    class Result
    {
        public $methods = [];
        public $error;

        public function append($method)
        {
            $this->methods[] = $method;
            return $this;
        }

        public function setError($error)
        {
            $this->error = $error;
        }
    }

    class ResultFactory
    {
        public function create()
        {
            return new Result();
        }
    }
}

namespace Magento\Shipping\Model\Carrier {
    interface CarrierInterface
    {
        public function collectRates(\Magento\Quote\Model\Quote\Address\RateRequest $request);
        public function getAllowedMethods();
    }

    abstract class AbstractCarrier
    {
        protected $_scopeConfig;
        protected $_logger;
        protected $_code;
        private $data;

        public function __construct($scopeConfig, $rateErrorFactory, $logger, array $data = [])
        {
            $this->_scopeConfig = $scopeConfig;
            $this->_logger = $logger;
            $this->data = $data;
        }

        public function getConfigFlag($field)
        {
            return $this->_scopeConfig->isSetFlag('carriers/' . $this->_code . '/' . $field);
        }

        public function getConfigData($field)
        {
            return $this->_scopeConfig->getValue('carriers/' . $this->_code . '/' . $field);
        }
    }
}
