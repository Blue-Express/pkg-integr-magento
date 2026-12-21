<?php declare(strict_types=1);

namespace BlueExpress\Shipping\Model\Carrier;

class ShippingPt extends AbstractBlueCarrier
{
    /** @var string */
    protected $_code = 'bxprioritario';

    /** @var string */
    protected $serviceType = 'PY';
}
