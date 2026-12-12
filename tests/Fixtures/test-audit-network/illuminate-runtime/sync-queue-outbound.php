<?php

declare(strict_types = 1);

require __DIR__ . '/vendor/autoload.php';

use Illuminate\Bus\Dispatcher as BusDispatcher;
use Illuminate\Container\Container;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcherContract;
use Illuminate\Contracts\Container\Container as ContainerContract;
use Illuminate\Contracts\Events\Dispatcher as EventsDispatcherContract;
use Illuminate\Events\Dispatcher as EventsDispatcher;
use Illuminate\Queue\SyncQueue;

final class SyncCustomerJob
{

    public function handle(): void
    {
        $proxy = parse_url((string) getenv('AI_OLYMPUS_NETWORK_PROXY'));
        $connection = stream_socket_client('tcp://' . $proxy['host'] . ':' . $proxy['port']);
        fwrite($connection, "CONNECT crm.invalid:443 HTTP/1.1\r\nHost: crm.invalid\r\n\r\n");
        fclose($connection);
    }

}

$container = new Container();
$container->instance(ContainerContract::class, $container);
$container->instance(BusDispatcherContract::class, new BusDispatcher($container));
$container->instance(EventsDispatcherContract::class, new EventsDispatcher($container));

$queue = new SyncQueue();
$queue->setContainer($container);
$queue->setConnectionName('sync');
$queue->push(new SyncCustomerJob());
