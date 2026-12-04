<?php
/**
 * Read-only rendering helpers for incoming Outlook correspondence.
 * Never modify outlook_messages.body_text: invitation reply processing relies
 * on the original imported text, including any [FH-...] tracking reference.
 */
final class IncomingMessageFormatter
{
    /** @return array{latest: string, quoted: string} */
    public static function split(string $body): array
    {
        // Some email clients insert a narrow no-break space into timestamps.
        $body = trim(str_replace(
            ["\r\n", "\r", "\xC2\xA0", "\xE2\x80\xAF"],
            ["\n", "\n", ' ', ' '],
            $body
        ));
        if ($body === '') {
            return ['latest' => '', 'quoted' => ''];
        }

        $markers = [
            // Gmail and other clients: "On Sat, Nov 21 ... wrote:". Earlier
            // HTML-to-text imports can glue this directly to a reference token
            // ("...a729On Sat...") or to the reply itself ("...schedule.On...").
            // Recognize the full quote heading, not only a word-bounded "On".
            '/On\s+(?:Mon(?:day)?|Tue(?:sday)?|Wed(?:nesday)?|Thu(?:rsday)?|Fri(?:day)?|Sat(?:urday)?|Sun(?:day)?|Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|Jun(?:e)?|Jul(?:y)?|Aug(?:ust)?|Sep(?:tember)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?|\d{1,2}\s+(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)[a-z]*)\b[^\n]{8,380}?\bwrote\s*:/iu',
            '/-{2,}\s*(?:Original Message|Forwarded message)\s*-{2,}/iu',
            '/\bBegin forwarded message\s*:/iu',
            '/\n[ \t]*>/',
            // Outlook quotes can arrive as multiline or flattened headers.
            '/(?:^|\n)[ \t]*From:[^\n]{1,300}\n[ \t]*Sent\s*:/iu',
            '/(?:\n|(?<=[.!?]))[ \t]*From:[^\n]{1,350}?\bSent\s*:/iu',
        ];
        $first = null;
        foreach ($markers as $marker) {
            if (preg_match($marker, $body, $match, PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }
            $position = $match[0][1];
            // A message consisting only of quoted mail has no separate reply.
            if ($position > 0 && trim(substr($body, 0, $position)) !== '' && ($first === null || $position < $first)) {
                $first = $position;
            }
        }
        if ($first === null) {
            return ['latest' => $body, 'quoted' => ''];
        }

        $latest = trim(substr($body, 0, $first));
        $quoted = trim(substr($body, $first));

        // Technical references can be accidentally glued to "On ... wrote:"
        // in historical messages. Hide only a trailing token in the read-only
        // presentation; keep its original value stored for reply matching.
        $latest = preg_replace('/[ \t]*\[?FH-[a-f0-9]{32}\]?[ \t]*$/i', '', $latest) ?? $latest;
        $latest = trim($latest);

        // Put the quoted message on its own lines when the import flattened it.
        $quoted = preg_replace('/(\bwrote\s*:)[ \t]*(?=\S)/iu', "$1\n\n", $quoted) ?? $quoted;
        return ['latest' => $latest, 'quoted' => $quoted];
    }

    /**
     * Discover invitation references solely for finding a read-only display
     * copy. These must also match the actual sent recipient before being used.
     * @return list<string>
     */
    public static function referenceTokens(string $body): array
    {
        if (preg_match_all('/\[?FH-([a-f0-9]{32})\]?/i', $body, $matches) !== false) {
            return array_slice(array_values(array_unique(array_map('strtolower', $matches[1]))), 0, 5);
        }
        return [];
    }

    /** Extract a quote heading for display above the original sent body. */
    public static function quoteHeader(string $quoted): string
    {
        $quoted = trim(str_replace(["\r\n", "\r"], "\n", $quoted));
        return preg_match('/\A([^\n]{1,400}?\bwrote\s*:)/iu', $quoted, $matches) === 1
            ? trim($matches[1])
            : '';
    }
}
