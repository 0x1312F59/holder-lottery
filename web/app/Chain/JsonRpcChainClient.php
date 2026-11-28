<?php

namespace App\Chain;

use Illuminate\Support\Facades\Http;

final class JsonRpcChainClient implements ChainClient
{
    public function __construct(private readonly string $url) {}

    public function chainId(): int
    {
        return Hex::toInt($this->rpc('eth_chainId'));
    }

    public function blockNumber(): int
    {
        return Hex::toInt($this->rpc('eth_blockNumber'));
    }

    public function block(int $number): ?array
    {
        $block = $this->rpc('eth_getBlockByNumber', [Hex::fromInt($number), false]);
        if ($block === null) {
            return null;
        }

        return ['number' => $number, 'hash' => strtolower($block['hash']), 'timestamp' => Hex::toInt($block['timestamp'])];
    }

    public function logs(string $address, int $fromBlock, int $toBlock): array
    {
        $result = $this->rpc('eth_getLogs', [[
            'address' => $address,
            'fromBlock' => Hex::fromInt($fromBlock),
            'toBlock' => Hex::fromInt($toBlock),
        ]]);
        $logs = [];
        foreach ($result as $log) {
            if (! empty($log['removed'])) {
                continue;
            }
            $logs[] = new Log(
                address: strtolower($log['address']),
                topics: array_map('strtolower', $log['topics']),
                data: strtolower($log['data']),
                blockNumber: Hex::toInt($log['blockNumber']),
                blockHash: strtolower($log['blockHash']),
                txHash: strtolower($log['transactionHash']),
                logIndex: Hex::toInt($log['logIndex']),
            );
        }

        return $logs;
    }

    public function call(string $to, string $data): string
    {
        return $this->rpc('eth_call', [['to' => $to, 'data' => $data], 'latest']);
    }

    public function transactionCount(string $address): int
    {
        return Hex::toInt($this->rpc('eth_getTransactionCount', [$address, 'pending']));
    }

    public function gasPrice(): int
    {
        return Hex::toInt($this->rpc('eth_gasPrice'));
    }

    public function sendRawTransaction(string $raw): string
    {
        return $this->rpc('eth_sendRawTransaction', [$raw]);
    }

    public function receipt(string $txHash): ?array
    {
        $receipt = $this->rpc('eth_getTransactionReceipt', [$txHash]);
        if ($receipt === null) {
            return null;
        }

        return ['status' => Hex::toInt($receipt['status']) === 1, 'blockNumber' => Hex::toInt($receipt['blockNumber'])];
    }

    /** Raw access for local-only development calls (time travel, mining, reorgs). */
    public function rpc(string $method, array $params = []): mixed
    {
        $response = Http::timeout(15)->acceptJson()
            ->post($this->url, ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params])
            ->throw()
            ->json();
        if (isset($response['error'])) {
            throw new RpcException("{$method}: ".($response['error']['message'] ?? json_encode($response['error'])));
        }

        return $response['result'] ?? null;
    }
}
