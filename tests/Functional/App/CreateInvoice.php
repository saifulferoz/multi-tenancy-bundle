<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Functional\App;

final readonly class CreateInvoice
{
    public function __construct(public string $title)
    {
    }
}
