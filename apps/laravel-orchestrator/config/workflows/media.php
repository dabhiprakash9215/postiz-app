<?php

use App\Orchestrator\Media\Clipping;
use App\Orchestrator\Media\ClippingClip;
use App\Orchestrator\Media\GenerateVideo;
use App\Orchestrator\Media\ProcessMedia;

return [
    ProcessMedia::TYPE => ProcessMedia::class,
    GenerateVideo::TYPE => GenerateVideo::class,
    Clipping::TYPE => Clipping::class,
    ClippingClip::TYPE => ClippingClip::class,
];
