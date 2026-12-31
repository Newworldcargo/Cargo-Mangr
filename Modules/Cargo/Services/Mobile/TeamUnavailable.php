<?php

namespace Modules\Cargo\Services\Mobile;

final class TeamUnavailable extends \Symfony\Component\HttpKernel\Exception\ConflictHttpException
{
    public function __construct()
    {
        parent::__construct('No eligible team. Refresh availability or dispatch manually.');
    }
}
