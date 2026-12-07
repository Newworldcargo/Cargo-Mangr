<?php

namespace Modules\Zra\Services;

use DateTimeImmutable;
use DomainException;

final class FiscalConfirmation
{
    public static function validate(array $body, string $environment): array
    {
        $data = $body['data'] ?? null;
        if (($body['resultCd'] ?? null) !== '000' || !is_array($data)) {
            throw new DomainException('The fiscal confirmation is incomplete.');
        }
        foreach (['sdcId', 'rcptSign', 'intrlData', 'mrcNo', 'vsdcRcptPbctDate', 'qrCodeUrl'] as $field) {
            if (!is_string($data[$field] ?? null) || trim($data[$field]) === '') {
                throw new DomainException('The fiscal confirmation is incomplete.');
            }
        }
        $number = $data['rcptNo'] ?? null;
        if ((!is_int($number) && !is_string($number)) || !preg_match('/^[1-9][0-9]{0,14}$/D', (string) $number)) {
            throw new DomainException('Invalid fiscal receipt number.');
        }
        $date = $data['vsdcRcptPbctDate'];
        $published = preg_match('/^[0-9]{14}$/D', $date) ? DateTimeImmutable::createFromFormat('!YmdHis', $date) : false;
        if (!$published || $published->format('YmdHis') !== $date) {
            throw new DomainException('Invalid fiscal receipt publication date.');
        }
        $link = $data['qrCodeUrl'];
        $url = parse_url($link);
        $host = strtolower($url['host'] ?? '');
        if (strlen($link) > 2048 || !filter_var($link, FILTER_VALIDATE_URL)
            || ($url['scheme'] ?? '') !== 'https' || ($host !== 'zra.org.zm' && !str_ends_with($host, '.zra.org.zm'))
            || isset($url['user']) || isset($url['pass']) || ($environment === 'production' && str_contains($host, 'sandbox'))) {
            throw new DomainException('The fiscal verification link is not valid.');
        }
        return $data;
    }
}
