<?php

namespace Veliu\OrderPrinter;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Veliu\OrderPrinter\Infra\Symfony\Messenger\WaitingReceiptLogger;

/** @psalm-api */
class Kernel extends BaseKernel implements CompilerPassInterface
{
    use MicroKernelTrait;

    /** Only the retry listener gets this logger: argument 2, there is no setting for it. */
    #[\Override]
    public function process(ContainerBuilder $container): void
    {
        $container->getDefinition('messenger.retry.send_failed_message_for_retry_listener')
            ->replaceArgument(2, new Reference(WaitingReceiptLogger::class));
    }
}
