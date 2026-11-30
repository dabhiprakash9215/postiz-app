<?php

use App\Orchestrator\Plugs\RunAutopost;
use App\Orchestrator\Plugs\AutopostSweep;
use App\Orchestrator\Plugs\Plugs;
use App\Orchestrator\Plugs\StartPlugs;

return [
    StartPlugs::TYPE => StartPlugs::class,
    Plugs::TYPE => Plugs::class,
    AutopostSweep::TYPE => AutopostSweep::class,
    RunAutopost::TYPE => RunAutopost::class,
];
