<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Functional\App;

use Doctrine\ORM\EntityManagerInterface;
use Feroz\MultiTenancyBundle\Tests\Functional\App\TenantData\Invoice;

final readonly class CreateInvoiceHandler
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function __invoke(CreateInvoice $message): void
    {
        $this->entityManager->persist(new Invoice($message->title));
        $this->entityManager->flush();
    }
}
