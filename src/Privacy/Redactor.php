<?php

namespace TheRealEdatta\Rustrak\Privacy;

use Illuminate\Support\Str;
use stdClass;

final class Redactor
{
    private const RULES = [
        '~((?:Duplicate entry|Incorrect integer value:) )\'.*?\'(?= for (?:key|column) |$)~is' => '$1[Filtered]',
        '~(\bKey \([^()\r\n]+\)=\()[^\r\n]*\)~i' => '$1[Filtered])',
        '~\[(?:aria-label|title|alt)=".*~is' => '[Filtered]',
        '~((?:https?|mysql|postgres(?:ql)?|redis)://)[^\s/@?#]+@~i' => '$1',
        '~((?:reset-password|resetear-password|password/reset|activar)/)[^/?#\s"{]+~i' => '$1[Filtered]',
        // Consume the whole path even without a query, so each slash is visited only once.
        '~((?:https?://|(?<!\w)/)[^\s?#"\'<>]*+)(?:[?#](?!\})[^\s"\'<>]*)?~i' => '$1',
        '~\b(Authorization|Cookie):(?!:)[^\r\n]*~i' => '$1: [Filtered]',
        '~\b(Bearer|Basic)\s+[^\s,;"\']+~i' => '$1 [Filtered]',
        '~\beyJ[\w-]*\.[\w-]+\.[\w-]*~' => '[Filtered]',
        '~(?<![\w.-])([\w.-]*(?:token|password|passwd|secret|api[_-]?key|sentry_key|signature)["\']?\s*(?:=|:(?!:))\s*)(?:"(?:[^"\\\\]++|\\\\.)*+"|\'[^\']*\'|[^\s&,;]+)~i' => '$1[Filtered]',
        '~[^\s<>"\'(),;:/=]{1,128}(?:@|%40)[^\s<>"\'(),;:/@&?]+\.[a-z][a-z0-9-]*\b~i' => '[email]',
    ];

    // Keep quoted table and column names for grouping, but redact double-quoted values too.
    private const SQL_VALUES = <<<'REGEX'
        ~
            (?: \b(?:from|join|into|update|table)\s+"[\w.]+"(?:\."[\w.]+")*
              | "[\w.]+"(?=\s*(?:[.=<>!]|(?:in|is|like|between)\b))
            ) (*SKIP)(*F)
          | '(?:[^'\\]++|\\.|'')*+(?:'|\\?\z)
          | "(?:[^"\\]++|\\.|"")*+(?:"|\\?\z)
          | \b\d+(?:\.\d+)?\b
          | /\*(?:[^*]++|\*(?!/))*+(?:\*/|\z) | --[^\n]*
        ~isx
        REGEX;

    public function __invoke(stdClass $payload, string $type): stdClass
    {
        if ($type === 'user_report') {
            unset($payload->name);
        }

        $clean = $this->clean($payload);
        $id = self::userId($payload->user->id ?? null);
        if ($id !== null) {
            $clean->user = (object) ['id' => $id];
        }

        return $clean;
    }

    public static function userId(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        // Rustrak counts affected users only when the ID is a string.
        $id = (string) $value;

        return ctype_digit($id) || Str::isUuid($id) || Str::isUlid($id) ? $id : null;
    }

    private function clean(mixed $value, string $key = ''): mixed
    {
        if (is_string($value)) {
            return $this->text($value, $key);
        }

        if (is_array($value)) {
            return array_map(fn ($item) => $this->clean($item, $key), $value);
        }

        if (! $value instanceof stdClass) {
            return $value;
        }

        $sql = ($value->op ?? $value->category ?? null) === 'db.sql.query';
        $clean = new stdClass;
        foreach ($value as $name => $child) {
            if ($name === 'user.id' || $name === 'sentry.user.id') {
                $id = self::userId($child->value ?? $child);
                if ($id !== null) {
                    $clean->$name = $child instanceof stdClass ? (object) ['value' => $id, 'type' => 'string'] : $id;
                }

                continue;
            }

            if ($this->sensitive($name, $child) || ($key === 'feedback' && $name === 'name')) {
                continue;
            }

            if ($name === 'request') {
                if ($child instanceof stdClass) {
                    $clean->request = $this->request($child);
                }

                continue;
            }

            // JS 11 span attributes wrap each field in a typed {value, type} object.
            $field = $name === 'value' ? $key : $name;
            if ($sql && in_array($name, ['description', 'message'], true)) {
                $field = 'sql';
            }
            $clean->{$this->text($name)} = $this->clean($child, $field);
        }

        return $clean;
    }

    private function request(stdClass $request): stdClass
    {
        $clean = $this->clean((object) array_intersect_key((array) $request, ['method' => true, 'url' => true]));

        // The browser SDK sends a string, while the PHP SDK can send an array of values.
        $headers = array_change_key_case((array) ($request->headers ?? []));
        $agent = $headers['user-agent'] ?? null;
        $agent = is_array($agent) ? ($agent[0] ?? null) : $agent;
        if (is_string($agent)) {
            $clean->headers = (object) ['User-Agent' => $this->text($agent)];
        }

        return $clean;
    }

    private function sensitive(string $key, mixed $value): bool
    {
        if (str_starts_with($key, 'gen_ai.usage.') && str_contains($key, '_tokens') && is_numeric($value->value ?? $value)) {
            return false;
        }

        return preg_match('/password|passwd|authorization|cookie|secret|token|api[_-]?key|sentry[_-]?key|signature|session[_-]?id|private[_-]?key/i', $key)
            || preg_match('/^(?:user|username|user_id|email|contact_email|ip|ip_address|client_ip|client\.address|http\.client_ip|did|vars|headers|query|query_string|fragment|params|bindings|request_body|response_body)$/i', $key)
            || preg_match('/^(?:(?:sentry\.)?user\.|enduser\.|http\.(?:request|response)\.(?:header|body)|(?:url|http)\.(?:query|fragment)|db\.(?:sql\.bindings|query\.parameter))/', $key);
    }

    private function text(string $value, string $key = ''): string
    {
        if (in_array($key, ['url', 'url.full', 'http.url', 'http.target', 'filename', 'abs_path', 'code_file'], true)) {
            $value = substr($value, 0, strcspn($value, '?#'));
        }

        // Laravel may have interpolated bindings, even if the SDK clipped the end of the exception.
        $start = strpos($value, ' (Connection: ');
        if ($start !== false && strpos($value, 'SQL: ', $start) !== false) {
            $value = substr($value, 0, $start).' [SQL]';
        }

        // Keep parameterized queries useful for grouping repeated database spans.
        if (in_array($key, ['sql', 'db.statement', 'db.query.text'], true)
            || preg_match('/^\s*(?:select|insert into|update\s+\S+\s+set|delete from|with\s+\S+\s+as|replace into)\s/i', $value)) {
            $value = preg_replace(self::SQL_VALUES, '?', $value) ?? '[SQL]';
        }

        return preg_replace(array_keys(self::RULES), array_values(self::RULES), $value) ?? '[Filtered]';
    }
}
