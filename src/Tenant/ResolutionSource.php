<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tenant;

enum ResolutionSource
{
    case Http;
    case Console;
    case Messenger;
    case Test;
}
