<?php

namespace App\Pdf;

use InvalidArgumentException;

/**
 * The official confirmation of receipt (UPO) as the facts a person wants to see: who received which document and when.
 * The XML with the Ministry's electronic signature stays the legal document; the PDF is a readable copy of it.
 */
final class UpoView
{
    private const NS = 'http://upo.schematy.mf.gov.pl/KSeF/v4-3';

    /**
     * @return array{receiver: string, session: string, context_nip: string, form: string, schema: string, documents: list<array{seller_nip: string, ksef_number: string, number: string, issued: string, sent_at: string, numbered_at: string, hash: string, mode: string}>}
     *
     * @throws InvalidArgumentException when the XML is not a UPO this reader knows
     */
    public static function parse(string $xml): array
    {
        $dom = new \DOMDocument;
        if (! @$dom->loadXML($xml) || $dom->documentElement?->localName !== 'Potwierdzenie') {
            throw new InvalidArgumentException(__('This is not a KSeF confirmation of receipt.'));
        }
        $xp = new \DOMXPath($dom);
        $xp->registerNamespace('u', self::NS);
        $text = fn (string $path, ?\DOMNode $in = null): string => trim((string) $xp->evaluate("string({$path})", $in));

        $documents = [];
        foreach ($xp->query('//u:Dokument') ?: [] as $node) {
            $documents[] = [
                'seller_nip' => $text('u:NipSprzedawcy', $node),
                'ksef_number' => $text('u:NumerKSeFDokumentu', $node),
                'number' => $text('u:NumerFaktury', $node),
                'issued' => $text('u:DataWystawieniaFaktury', $node),
                'sent_at' => self::time($text('u:DataPrzeslaniaDokumentu', $node)),
                'numbered_at' => self::time($text('u:DataNadaniaNumeruKSeF', $node)),
                'hash' => $text('u:SkrotDokumentu', $node),
                'mode' => $text('u:TrybWysylki', $node),
            ];
        }
        if ($documents === []) {
            throw new InvalidArgumentException(__('This is not a KSeF confirmation of receipt.'));
        }

        return [
            'receiver' => $text('//u:NazwaPodmiotuPrzyjmujacego'),
            'session' => $text('//u:NumerReferencyjnySesji'),
            'context_nip' => $text('//u:Uwierzytelnienie/u:IdKontekstu/u:Nip'),
            'form' => $text('//u:KodFormularza'),
            'schema' => $text('//u:NazwaStrukturyLogicznej'),
            'documents' => $documents,
        ];
    }

    /** "2026-11-29T20:56:14.298+01:00" → "2026-11-29 20:56:14" in the same offset the Ministry wrote it in. */
    private static function time(string $iso): string
    {
        return preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2}:\d{2})/', $iso, $m) === 1 ? "{$m[1]} {$m[2]}" : $iso;
    }
}
