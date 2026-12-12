<?php

declare(strict_types = 1);

// Consumer fixture for the scanner's real risk shape. A Laravel test can dispatch this job with
// QUEUE_CONNECTION=sync. The scanner blocks the client's CONNECT request on its loopback proxy,
// before crm.invalid can resolve or receive a request.

final class SyncQueue
{

    public function dispatch(object $job): void
    {
        $job->handle();
    }

}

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

(new SyncQueue())->dispatch(new SyncCustomerJob());
