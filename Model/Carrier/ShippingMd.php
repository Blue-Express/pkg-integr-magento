<?php declare(strict_types=1);

namespace BlueExpress\Shipping\Model\Carrier;

class ShippingMd extends AbstractBlueCarrier
{
    /** @var string */
    protected $_code = 'bxsameday';

    /** @var string */
    protected $serviceType = 'MD';
}
