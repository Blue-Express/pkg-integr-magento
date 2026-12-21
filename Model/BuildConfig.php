<?php declare(strict_types=1);

namespace BlueExpress\Shipping\Model;

/**
 * Valores de build. Los scripts build_qa_zip.bat / build_prod_zip.bat reescriben
 * este archivo SOLO en el stage; no commitear valores reales.
 */
class BuildConfig
{
    const ENV = 'pdn';
    const ORCHESTRATOR_URL = 'PON_AQUI_LA_URL';
    const PLUGIN_VERSION = '1.1.0';
    const API_KEY = 'PON_AQUI_API_KEY';
}
