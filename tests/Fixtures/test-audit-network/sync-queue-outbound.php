<?php

declare(strict_types = 1);

// Consumer fixture for the scanner's real risk shape. A Laravel test can dispatch this job with
// QUEUE_CONNECTION=sync. The scanner blocks the client's CONNECT request on its loopback proxy,
// before crm.invalid can resolve or receive a request.

interface SyncQueueJob
{

    public function handle(): void;

}

final class SyncQueue
{

    public function dispatch(SyncQueueJob $job): void
    {
        $job->handle();
    }

}

final class SyncCustomerJob implements SyncQueueJob
{

    public function handle(): void
    {
        $proxy = parse_url((string) getenv('AI_OLYMPUS_NETWORK_PROXY'));

        if ($proxy === false || !isset($proxy['host'], $proxy['port']) || !is_string($proxy['host']) || !is_int($proxy['port'])) {
            throw new RuntimeException('The loopback proxy address is invalid.');
        }

        $connection = @stream_socket_client('tcp://' . $proxy['host'] . ':' . $proxy['port']);

        if (!is_resource($connection)) {
            throw new RuntimeException('Could not connect to the loopback proxy.');
        }

        try {
            $written = fwrite($connection, "CONNECT crm.invalid:443 HTTP/1.1\r\nHost: crm.invalid\r\n\r\n");

            if ($written === false) {
                throw new RuntimeException('Could not write the proxy request.');
            }
        } finally {
            fclose($connection);
        }
    }

}

(new SyncQueue())->dispatch(new SyncCustomerJob());
