<?php

namespace App\Social\Plugs;

use App\Social\LinkedIn;

class LinkedInPlugs extends LinkedIn implements ChannelPlugs
{
    use LinkedInPostPlugs;

    public function plugs(): array
    {
        return [];
    }
}
