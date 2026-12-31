<?php

namespace Modules\CustomerPortalApi\Services\Pricing;

final class RoadRoutingUnavailable extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('ROAD_ROUTING_UNAVAILABLE');
    }
}
