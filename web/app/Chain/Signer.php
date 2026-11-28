<?php

namespace App\Chain;

use kornrunner\Ethereum\Transaction;
use kornrunner\Keccak;
use Mdanter\Ecc\Curves\CurveFactory;
use Mdanter\Ecc\Curves\SecgCurve;

/** Signs and sends transactions from one key. */
final class Signer
{
    private readonly string $privateKey;

    public function __construct(private readonly ChainClient $chain, string $privateKey)
    {
        $this->privateKey = Hex::strip($privateKey);
    }

    public function address(): string
    {
        return self::addressOf($this->privateKey);
    }

    public static function addressOf(string $privateKey): string
    {
        $generator = CurveFactory::getGeneratorByName(SecgCurve::NAME_SECP_256K1);
        $point = $generator->getPrivateKeyFrom(gmp_init(Hex::strip($privateKey), 16))->getPublicKey()->getPoint();
        $public = str_pad(gmp_strval($point->getX(), 16), 64, '0', STR_PAD_LEFT)
            .str_pad(gmp_strval($point->getY(), 16), 64, '0', STR_PAD_LEFT);

        return '0x'.substr(Keccak::hash(hex2bin($public), 256), -40);
    }

    /** Signs a call to `$to` with `$data` and broadcasts it; returns the transaction hash. */
    public function send(string $to, string $data, int $gasLimit = 300_000): string
    {
        $transaction = new Transaction(
            Hex::fromInt($this->chain->transactionCount($this->address())),
            Hex::fromInt($this->chain->gasPrice()),
            Hex::fromInt($gasLimit),
            $to,
            '',
            $data,
        );

        return $this->chain->sendRawTransaction('0x'.$transaction->getRaw($this->privateKey, $this->chain->chainId()));
    }
}
