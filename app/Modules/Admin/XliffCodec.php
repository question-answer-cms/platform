<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

use DOMDocument;
use DOMElement;
use InvalidArgumentException;
use XMLWriter;

/**
 * Deterministic XLIFF 2.0 exporter and XXE-safe parser (I18N-007).
 *
 * Exports sort units by key with LF line endings and omit timestamps so repeated exports
 * produce byte-for-byte identical diffs. Imports reject DOCTYPE/ENTITY declarations and
 * disable external network loading.
 */
final class XliffCodec
{
    public const XLIFF_NS = 'urn:oasis:names:tc:xliff:document:2.0';

    /**
     * Export message units as deterministic XLIFF 2.0 XML.
     *
     * @param array<string, array{source: string, target: ?string}> $units Unit ID => source/target pair.
     */
    public function export(
        string $sourceLocale,
        string $targetLocale,
        string $domain,
        array $units,
    ): string {
        ksort($units, SORT_STRING);

        $writer = new XMLWriter();
        $writer->openMemory();
        $writer->setIndent(true);
        $writer->setIndentString('  ');
        $writer->startDocument('1.0', 'UTF-8');
        $writer->startElementNS(null, 'xliff', self::XLIFF_NS);
        $writer->writeAttribute('version', '2.0');
        $writer->writeAttribute('srcLang', $sourceLocale);
        $writer->writeAttribute('trgLang', $targetLocale);

        $writer->startElement('file');
        $writer->writeAttribute('id', $domain);

        foreach ($units as $id => $pair) {
            $writer->startElement('unit');
            $writer->writeAttribute('id', $id);
            $writer->startElement('segment');
            $writer->writeElement('source', $pair['source']);

            if ($pair['target'] !== null) {
                $writer->writeElement('target', $pair['target']);
            }

            $writer->endElement();
            $writer->endElement();
        }

        $writer->endElement();
        $writer->endElement();
        $writer->endDocument();

        return str_replace("\r\n", "\n", $writer->outputMemory());
    }

    /**
     * Parse an XLIFF 2.0 document safely (rejects DOCTYPE/ENTITY to prevent XXE).
     *
     * @return array{sourceLocale: string, targetLocale: string, domain: string, units: array<string, array{source: string, target: string}>}
     *
     * @throws InvalidArgumentException When XML is malformed, contains DOCTYPE/ENTITY, or is not XLIFF 2.0.
     */
    public function parse(string $xml): array
    {
        if (trim($xml) === '') {
            throw new InvalidArgumentException('XLIFF payload must not be empty.');
        }

        if (preg_match('/<!(?:DOCTYPE|ENTITY)\b/i', $xml) === 1) {
            throw new InvalidArgumentException('XLIFF payload must not contain DOCTYPE or ENTITY declarations.');
        }

        $dom = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);

        try {
            $loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            libxml_clear_errors();
        } finally {
            libxml_use_internal_errors($previous);
        }

        if (!$loaded || !$dom->documentElement instanceof DOMElement) {
            throw new InvalidArgumentException('Malformed XLIFF XML document.');
        }

        $root = $dom->documentElement;

        if ($root->localName !== 'xliff' || $root->namespaceURI !== self::XLIFF_NS) {
            throw new InvalidArgumentException('Root element must be XLIFF 2.0.');
        }

        if ($root->getAttribute('version') !== '2.0') {
            throw new InvalidArgumentException('Only XLIFF version 2.0 is supported.');
        }

        $sourceLocale = trim($root->getAttribute('srcLang'));
        $targetLocale = trim($root->getAttribute('trgLang'));

        if ($sourceLocale === '' || $targetLocale === '') {
            throw new InvalidArgumentException('XLIFF document must declare srcLang and trgLang attributes.');
        }

        $fileNodes = $root->getElementsByTagNameNS(self::XLIFF_NS, 'file');
        $firstFile = $fileNodes->item(0);
        $domain = $firstFile instanceof DOMElement && trim($firstFile->getAttribute('id')) !== ''
            ? trim($firstFile->getAttribute('id'))
            : 'default';

        $units = [];
        $unitNodes = $root->getElementsByTagNameNS(self::XLIFF_NS, 'unit');

        for ($i = 0; $i < $unitNodes->length; $i++) {
            $unitEl = $unitNodes->item($i);

            if (!$unitEl instanceof DOMElement) {
                continue;
            }

            $id = trim($unitEl->getAttribute('id'));

            if ($id === '') {
                throw new InvalidArgumentException('Every XLIFF unit must have a non-empty id attribute.');
            }

            $sourceEl = $unitEl->getElementsByTagNameNS(self::XLIFF_NS, 'source')->item(0);
            $targetEl = $unitEl->getElementsByTagNameNS(self::XLIFF_NS, 'target')->item(0);

            if (!$targetEl instanceof DOMElement) {
                continue;
            }

            $units[$id] = [
                'source' => $sourceEl instanceof DOMElement ? $sourceEl->textContent : '',
                'target' => $targetEl->textContent,
            ];
        }

        ksort($units, SORT_STRING);

        return [
            'sourceLocale' => $sourceLocale,
            'targetLocale' => $targetLocale,
            'domain' => $domain,
            'units' => $units,
        ];
    }
}
