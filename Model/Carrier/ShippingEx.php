<?php declare(strict_types=1);

namespace BlueExpress\Shipping\Model\Carrier;

class ShippingEx extends AbstractBlueCarrier
{
    /** @var string */
    protected $_code = 'bxexpress';

    /** @var string */
    protected $serviceType = 'EX';
}
