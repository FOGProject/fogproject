<?php
/**
 * What a frozen version of the REST API may not change in its OpenAPI
 * document (ADR 0050, section 5 and "The change policy of a frozen v2").
 *
 * The rule knows the direction of a schema. One that only a request uses may
 * get looser, and one that only an answer uses may promise more. A schema that
 * both use may do neither. The body of a webhook is an answer: the server
 * sends it.
 *
 * What passes:
 * - a new path, operation, component, tag, header or media type;
 * - a new optional parameter, and a new optional body;
 * - a new property. In a request it may not be a new entry of `required`;
 * - a new enum value, when a client was told to expect one;
 * - a looser limit in a request;
 * - other words in a description, title, summary or example, and any x-fog key
 *   of a schema.
 * Everything else fails. So does a rule on input that a schema did not have,
 * such as a new `maxLength`, and a new permission for an operation.
 *
 * Included by tests, never run: run-all.sh globs tests/*.test.* only.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

/**
 * Compares a captured document with the current one.
 */
final class OpenApiFrozen
{
    /** A client sends it. */
    const REQUEST = 1;
    /** A client reads it. */
    const ANSWER = 2;
    /** Words for a reader, which are no contract. */
    const PROSE = ['title', 'summary', 'description', 'example', 'examples', 'externalDocs', '$comment'];
    /** Limits where a larger value is looser, and where a smaller one is. */
    const UPPER = ['maxLength', 'maximum', 'exclusiveMaximum', 'maxItems', 'maxProperties'];
    const LOWER = ['minLength', 'minimum', 'exclusiveMinimum', 'minItems', 'minProperties'];
    /** Keys of a schema with a rule of their own. */
    const RULED = ['properties', 'required', 'enum', 'type', 'items', 'additionalProperties', 'not', 'allOf', 'anyOf', 'oneOf'];
    /** Keys that change a request or who may send it, so a new one is a break. */
    const BINDING = ['security', 'style', 'explode', 'allowReserved', 'x-fog-permission', 'x-fog-token-scope'];
    /** What says that an enum can grow. */
    const OPEN = '/list is open|values can be added|must accept/i';

    /** @var \stdClass */
    private $_was;
    /** @var \stdClass */
    private $_now;
    /** @var bool */
    private $_openEnums;
    /** @var string[] */
    private $_misses = [];
    /** @var array<string, int> The directions of each component schema. */
    private $_directions = [];

    /**
     * @param \stdClass $was       The captured document.
     * @param \stdClass $now       The current document.
     * @param bool      $openEnums Whether every enum of the version is open.
     */
    private function __construct(\stdClass $was, \stdClass $now, $openEnums)
    {
        $this->_was = $was;
        $this->_now = $now;
        $this->_openEnums = $openEnums;
    }
    /**
     * Every break, as "<JSON pointer>: <what>".
     *
     * @param \stdClass $was       The captured document.
     * @param \stdClass $now       The current document.
     * @param bool      $openEnums Whether every enum of the version is open.
     *
     * @return string[]
     */
    public static function misses(\stdClass $was, \stdClass $now, $openEnums)
    {
        $self = new self($was, $now, $openEnums);
        $self->_document();

        return $self->_misses;
    }
    /**
     * The contract of a document as text, for the captured copy: no prose, the
     * keys sorted, and a line of its own for each operation and each field. So
     * other words need no new capture, and git merges two additions.
     *
     * @param \stdClass $document The document.
     *
     * @return string JSON.
     */
    public static function text(\stdClass $document)
    {
        return self::_lines(self::_contract($document), []) . "\n";
    }
    /**
     * @param mixed $node A part of a document.
     *
     * @return mixed It with sorted keys and no prose.
     */
    private static function _contract($node)
    {
        if (is_array($node)) {
            return array_map([self::class, '_contract'], $node);
        }
        if (!$node instanceof \stdClass) {
            return $node;
        }
        $kept = [];
        foreach (get_object_vars($node) as $key => $value) {
            // A field can have the name "description". Its value is a schema.
            if (is_string($value) && in_array($key, self::PROSE, true)) {
                // This text says that an enum is open, which is a rule.
                if ('description' !== $key || !preg_match(self::OPEN, $value, $open)) {
                    continue;
                }
                $value = strtolower($open[0]);
            }
            $kept[$key] = self::_contract($value);
        }
        ksort($kept, SORT_STRING);

        return (object)$kept;
    }
    /**
     * @param mixed    $node A part of a document.
     * @param string[] $at   The keys that lead to it.
     *
     * @return string
     */
    private static function _lines($node, array $at)
    {
        $deep = 'components' === ($at[0] ?? '') ? 5 : 3;
        if (!$node instanceof \stdClass || count($at) >= $deep || [] === get_object_vars($node)) {
            return (string)json_encode($node, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        $lines = [];
        foreach (get_object_vars($node) as $key => $value) {
            $lines[] = json_encode((string)$key, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                . ': ' . self::_lines($value, array_merge($at, [(string)$key]));
        }

        return "{\n" . implode(",\n", $lines) . "\n}";
    }
    /**
     * @return void
     */
    private function _document()
    {
        $this->_findDirections($this->_was);
        $this->_findDirections($this->_now);
        foreach (['openapi', 'servers', 'security'] as $key) {
            $this->_same($this->_was->{$key} ?? null, $this->_now->{$key} ?? null, "/$key");
        }
        $this->_same($this->_was->info->{'x-fog-stability'} ?? null, $this->_now->info->{'x-fog-stability'} ?? null, '/info/x-fog-stability');
        // The minor part counts the additions.
        $this->_same((int)($this->_was->info->version ?? 0), (int)($this->_now->info->version ?? 0), '/info/version');
        $this->_kept($this->_was, $this->_now, '', ['info', 'openapi', 'servers', 'security', 'tags', 'paths', 'webhooks', 'components']);
        $names = array_column((array)($this->_now->tags ?? []), 'name');
        foreach (array_diff(array_column((array)($this->_was->tags ?? []), 'name'), $names) as $gone) {
            $this->_misses[] = "/tags: $gone removed";
        }
        foreach (['paths' => false, 'webhooks' => true] as $root => $sent) {
            foreach ($this->_pairs($this->_was->{$root} ?? null, $this->_now->{$root} ?? null, "/$root") as $ptr => list($was, $now)) {
                if (isset($now->parameters) && !isset($was->parameters)) {
                    $this->_parameters([], (array)$now->parameters, "$ptr/parameters", $sent);
                }
                foreach ($this->_pairs($was, $now, $ptr) as $at => list($a, $b)) {
                    $a instanceof \stdClass && $b instanceof \stdClass
                        ? $this->_operation($a, $b, $at, $sent)
                        : $this->_same($a, $b, $at);
                }
            }
        }
        foreach ($this->_pairs($this->_was->components ?? null, $this->_now->components ?? null, '/components') as $kind => list($was, $now)) {
            foreach ($this->_pairs($was, $now, $kind) as $ptr => list($a, $b)) {
                $this->_component(basename($kind), $a, $b, $ptr);
            }
        }
    }
    /**
     * @param string $kind The kind of component, as `schemas`.
     * @param mixed  $was  The captured one.
     * @param mixed  $now  The current one.
     * @param string $ptr  Its JSON pointer.
     *
     * @return void
     */
    private function _component($kind, $was, $now, $ptr)
    {
        if ('schemas' === $kind) {
            // One that nothing names is checked both ways.
            $this->_schema($was, $now, $ptr, $this->_directions[substr($ptr, strlen('/components/schemas/'))] ?? 3);
        } elseif ('parameters' === $kind) {
            $this->_parameter($was, $now, $ptr, self::REQUEST);
        } elseif ('headers' === $kind) {
            $this->_header($was, $now, $ptr);
        } else {
            $this->_additive($was, $now, $ptr);
        }
    }
    /**
     * @param \stdClass $was  The captured operation.
     * @param \stdClass $now  The current one.
     * @param string    $ptr  Its JSON pointer.
     * @param bool      $sent Whether the server sends the request (a webhook).
     *
     * @return void
     */
    private function _operation(\stdClass $was, \stdClass $now, $ptr, $sent)
    {
        $this->_parameters((array)($was->parameters ?? []), (array)($now->parameters ?? []), "$ptr/parameters", $sent);
        $body = $now->requestBody ?? null;
        if (isset($was->requestBody)) {
            if (!$body instanceof \stdClass) {
                $this->_misses[] = "$ptr/requestBody: removed";
            } else {
                $this->_media($was->requestBody, $body, "$ptr/requestBody", $sent ? self::ANSWER : self::REQUEST);
            }
        }
        if (!$sent && !empty($body->required) && empty($was->requestBody->required)) {
            $this->_misses[] = "$ptr/requestBody: is now required";
        }
        foreach (array_diff_key((array)($now->responses ?? null), (array)($was->responses ?? null)) as $code => $unused) {
            $this->_misses[] = "$ptr/responses/$code: new status code";
        }
        foreach ($this->_pairs($was->responses ?? null, $now->responses ?? null, "$ptr/responses") as $at => list($a, $b)) {
            $this->_media($a, $b, $at, self::ANSWER);
            $this->_kept($a, $b, $at, ['$ref', 'content', 'headers']);
            foreach ($this->_pairs($a->headers ?? null, $b->headers ?? null, "$at/headers") as $header => list($x, $y)) {
                $this->_header($x, $y, $header);
            }
        }
        $this->_kept($was, $now, $ptr, ['parameters', 'requestBody', 'responses', 'tags']);
    }
    /**
     * The media types of a body, and their schemas.
     *
     * @param mixed  $was       The captured body.
     * @param mixed  $now       The current one.
     * @param string $ptr       Its JSON pointer.
     * @param int    $direction REQUEST or ANSWER.
     *
     * @return void
     */
    private function _media($was, $now, $ptr, $direction)
    {
        $this->_same($was->{'$ref'} ?? null, $now->{'$ref'} ?? null, "$ptr/\$ref");
        if (self::ANSWER === $direction && !empty($was->required) && empty($now->required)) {
            $this->_misses[] = "$ptr: may now be absent";
        }
        foreach ($this->_pairs($was->content ?? null, $now->content ?? null, "$ptr/content") as $at => list($a, $b)) {
            $this->_schema($a->schema ?? null, $b->schema ?? null, "$at/schema", $direction);
        }
    }
    /**
     * @param mixed  $was The captured header.
     * @param mixed  $now The current one.
     * @param string $ptr Its JSON pointer.
     *
     * @return void
     */
    private function _header($was, $now, $ptr)
    {
        $this->_schema($was->schema ?? null, $now->schema ?? null, "$ptr/schema", self::ANSWER);
        $this->_kept($was, $now, $ptr, ['schema']);
    }
    /**
     * Matches parameters by name and place, so their order is free.
     *
     * @param array  $was  The captured list.
     * @param array  $now  The current one.
     * @param string $ptr  Its JSON pointer.
     * @param bool   $sent Whether the server sends the request.
     *
     * @return void
     */
    private function _parameters(array $was, array $now, $ptr, $sent)
    {
        $was = $this->_byName($this->_was, $was);
        $now = $this->_byName($this->_now, $now);
        foreach ($was as $id => $parameter) {
            if (!isset($now[$id])) {
                $this->_misses[] = "$ptr: $id removed";
                continue;
            }
            $this->_parameter($parameter, $now[$id], "$ptr/$id", $sent ? self::ANSWER : self::REQUEST);
        }
        foreach (array_diff_key($now, $was) as $id => $parameter) {
            if (!$sent && !empty($parameter->required)) {
                $this->_misses[] = "$ptr: $id is new and required";
            }
        }
    }
    /**
     * @param \stdClass $document The document that holds the components.
     * @param array     $list     The parameters.
     *
     * @return array<string, \stdClass>
     */
    private function _byName(\stdClass $document, array $list)
    {
        $found = [];
        foreach ($list as $parameter) {
            $name = isset($parameter->{'$ref'}) ? basename($parameter->{'$ref'}) : null;
            $parameter = null === $name ? $parameter : ($document->components->parameters->{$name} ?? null);
            if (!$parameter instanceof \stdClass) {
                $this->_misses[] = "a parameter does not resolve: $name";
                continue;
            }
            $found[$parameter->name . ' in ' . $parameter->in] = $parameter;
        }

        return $found;
    }
    /**
     * @param mixed  $was       The captured parameter.
     * @param mixed  $now       The current one.
     * @param string $ptr       Its JSON pointer.
     * @param int    $direction REQUEST, or ANSWER for one of a webhook.
     *
     * @return void
     */
    private function _parameter($was, $now, $ptr, $direction)
    {
        if (self::REQUEST === $direction && empty($was->required) && !empty($now->required)) {
            $this->_misses[] = "$ptr: is now required";
        }
        if (self::ANSWER === $direction && !empty($was->required) && empty($now->required)) {
            $this->_misses[] = "$ptr: may now be absent";
        }
        $this->_schema($was->schema ?? null, $now->schema ?? null, "$ptr/schema", $direction);
        $this->_kept($was, $now, $ptr, ['schema', 'required']);
    }
    /**
     * @param mixed  $was       The captured schema.
     * @param mixed  $now       The current one.
     * @param string $ptr       Its JSON pointer.
     * @param int    $direction REQUEST, ANSWER, or both.
     *
     * @return void
     */
    private function _schema($was, $now, $ptr, $direction)
    {
        if (!$was instanceof \stdClass || !$now instanceof \stdClass) {
            $this->_same($was, $now, $ptr);

            return;
        }
        if (self::REQUEST === $direction && isset($now->anyOf) && $this->_fitsAnyOf($was, $now, $ptr)) {
            return;
        }
        if ($direction & self::REQUEST && isset($now->properties) && !isset($was->properties)) {
            $this->_misses[] = "$ptr/properties: a request that took any field now has rules for some";
        }
        foreach ($this->_pairs($was->properties ?? null, $now->properties ?? null, "$ptr/properties") as $at => list($a, $b)) {
            $this->_schema($a, $b, $at, $direction);
        }
        $this->_required((array)($was->required ?? []), (array)($now->required ?? []), "$ptr/required", $direction);
        $this->_enum($was, $now, $ptr, $direction);
        $this->_type((array)($was->type ?? []), (array)($now->type ?? []), "$ptr/type", $direction);
        foreach (['items', 'additionalProperties', 'not'] as $key) {
            // A request that took no unknown field may take one.
            if (self::REQUEST === $direction && 'not' !== $key && isset($was->{$key}) && in_array($now->{$key} ?? null, [null, true], true)) {
                continue;
            }
            $this->_schema($was->{$key} ?? null, $now->{$key} ?? null, "$ptr/$key", $direction);
        }
        foreach (['allOf', 'anyOf', 'oneOf'] as $key) {
            $a = (array)($was->{$key} ?? []);
            $b = (array)($now->{$key} ?? []);
            if (count($a) !== count($b)) {
                $this->_misses[] = "$ptr/$key: has " . count($b) . ' parts, not ' . count($a);
                continue;
            }
            foreach ($a as $i => $part) {
                $this->_schema($part, $b[$i], "$ptr/$key/$i", $direction);
            }
        }
        foreach (array_keys((array)$was + (array)$now) as $key) {
            if (!in_array($key, self::PROSE, true) && !in_array($key, self::RULED, true) && 0 !== strpos((string)$key, 'x-fog-')) {
                $this->_keyword((string)$key, $was->{$key} ?? null, $now->{$key} ?? null, "$ptr/$key", $direction);
            }
        }
    }
    /**
     * @param array  $was       The captured names.
     * @param array  $now       The current names.
     * @param string $ptr       The JSON pointer.
     * @param int    $direction REQUEST, ANSWER, or both.
     *
     * @return void
     */
    private function _required(array $was, array $now, $ptr, $direction)
    {
        if ($direction & self::REQUEST && $added = array_diff($now, $was)) {
            $this->_misses[] = "$ptr: a request must now hold " . implode(', ', $added);
        }
        if ($direction & self::ANSWER && $gone = array_diff($was, $now)) {
            $this->_misses[] = "$ptr: an answer may now leave out " . implode(', ', $gone);
        }
    }
    /**
     * @param \stdClass $was       The captured schema.
     * @param \stdClass $now       The current one.
     * @param string    $ptr       The JSON pointer of the schema.
     * @param int       $direction REQUEST, ANSWER, or both.
     *
     * @return void
     */
    private function _enum(\stdClass $was, \stdClass $now, $ptr, $direction)
    {
        if (isset($was->enum) !== isset($now->enum)) {
            if (isset($now->enum) || self::REQUEST !== $direction) {
                $this->_misses[] = "$ptr/enum: " . (isset($now->enum) ? 'is new' : 'removed');
            }

            return;
        }
        $a = array_map('json_encode', $was->enum ?? []);
        $b = array_map('json_encode', $now->enum ?? []);
        if ($gone = array_diff($a, $b)) {
            $this->_misses[] = "$ptr/enum: lost " . implode(', ', $gone);
        }
        $open = $this->_openEnums || preg_match(self::OPEN, (string)($was->description ?? ''));
        if (!$open && self::REQUEST !== $direction && $added = array_diff($b, $a)) {
            $this->_misses[] = "$ptr/enum: a closed list got " . implode(', ', $added);
        }
    }
    /**
     * @param array  $was       The captured types.
     * @param array  $now       The current types.
     * @param string $ptr       The JSON pointer.
     * @param int    $direction REQUEST, ANSWER, or both.
     *
     * @return void
     */
    private function _type(array $was, array $now, $ptr, $direction)
    {
        if (self::REQUEST === $direction && $was && in_array('number', $now, true)) {
            // A whole number is a number.
            $was = array_diff($was, ['integer']) ?: ['number'];
        }
        $wider = array_diff($now, $was) || (!$now && $was);
        if (array_diff($was, $now) && $now || (!$was && $now) || ($wider && self::REQUEST !== $direction)) {
            $this->_misses[] = "$ptr: " . json_encode($was) . ' became ' . json_encode($now);
        }
    }
    /**
     * Whether a request that was right still fits a choice of schemas, so that
     * the choice only adds.
     *
     * @param \stdClass $was The captured schema, or its own choice.
     * @param \stdClass $now The current choice.
     * @param string    $ptr The JSON pointer.
     *
     * @return bool
     */
    private function _fitsAnyOf(\stdClass $was, \stdClass $now, $ptr)
    {
        $only = static function (\stdClass $schema) {
            return ['anyOf'] === array_values(array_diff(array_keys((array)$schema), self::PROSE));
        };
        if (!$only($now)) {
            return false;
        }
        $misses = $this->_misses;
        foreach ($only($was) ? $was->anyOf : [$was] as $part) {
            $fits = false;
            foreach ($now->anyOf as $choice) {
                $this->_misses = [];
                $this->_schema($part, $choice, $ptr, self::REQUEST);
                $fits = $fits || [] === $this->_misses;
            }
            if (!$fits) {
                $this->_misses = $misses;

                return false;
            }
        }
        $this->_misses = $misses;

        return true;
    }
    /**
     * Any other keyword of a schema.
     *
     * @param string $key       The keyword.
     * @param mixed  $was       The captured value.
     * @param mixed  $now       The current one.
     * @param string $ptr       The JSON pointer.
     * @param int    $direction REQUEST, ANSWER, or both.
     *
     * @return void
     */
    private function _keyword($key, $was, $now, $ptr, $direction)
    {
        // Read-only became writable, or an item is now deprecated.
        if (('readOnly' === $key && !$now) || ('deprecated' === $key && $now)) {
            return;
        }
        // A looser limit is no break for a request, nor for an answer that shows
        // a field with the limit that a request has now.
        if (null !== $was && ($direction & self::REQUEST || $this->_isSent($now, $ptr)) && (in_array($key, self::UPPER, true) || in_array($key, self::LOWER, true))
            && (null === $now || (in_array($key, self::UPPER, true) ? $now >= $was : $now <= $was))
        ) {
            return;
        }
        if (self::REQUEST === $direction && '$ref' !== $key && 'default' !== $key && null !== $was && null === $now) {
            return;
        }
        $this->_same($was, $now, $ptr);
    }
    /**
     * Whether a request can set the field of this answer, with this limit. The
     * schema <Name> of an answer has <Name>Create, <Name>Patch or <Name>Replace.
     *
     * @param mixed  $limit The current limit.
     * @param string $ptr   The JSON pointer of the limit.
     *
     * @return bool
     */
    private function _isSent($limit, $ptr)
    {
        if (!preg_match('#^/components/schemas/([^/]+)/properties/([^/]+)/([^/]+)$#', $ptr, $at)) {
            return false;
        }
        foreach (['Create', 'Patch', 'Replace'] as $request) {
            $field = $this->_now->components->schemas->{$at[1] . $request}->properties->{$at[2]} ?? null;
            if (null !== $field && ($field->{$at[3]} ?? null) === $limit) {
                return true;
            }
        }

        return false;
    }
    /**
     * Every captured key but the ones named is the same. A new key passes.
     *
     * @param mixed    $was  The captured object.
     * @param mixed    $now  The current one.
     * @param string   $ptr  Its JSON pointer.
     * @param string[] $skip The keys with a rule of their own.
     *
     * @return void
     */
    private function _kept($was, $now, $ptr, array $skip)
    {
        foreach (array_diff_key((array)$was, array_flip($skip), array_flip(self::PROSE), ['x-fog-deprecated-aliases' => 1]) as $key => $value) {
            $this->_additive($value, $now->{$key} ?? null, "$ptr/$key");
        }
        foreach (self::BINDING as $key) {
            if (isset($now->{$key}) && !isset($was->{$key})) {
                $this->_misses[] = "$ptr/$key: is new";
            }
        }
    }
    /**
     * An object may gain keys. Any other value stays as it was.
     *
     * @param mixed  $was The captured value.
     * @param mixed  $now The current one.
     * @param string $ptr Its JSON pointer.
     *
     * @return void
     */
    private function _additive($was, $now, $ptr)
    {
        if (!$was instanceof \stdClass || !$now instanceof \stdClass) {
            $this->_same($was, $now, $ptr);

            return;
        }
        foreach ($this->_pairs($was, $now, $ptr) as $at => list($a, $b)) {
            if (!is_string($a) || !in_array(basename($at), self::PROSE, true)) {
                $this->_additive($a, $b, $at);
            }
        }
    }
    /**
     * The values of two maps by key. A captured key that is gone is a break.
     *
     * @param mixed  $was The captured map.
     * @param mixed  $now The current one.
     * @param string $ptr The JSON pointer of the map.
     *
     * @return array<string, array> The pointer => [captured, current].
     */
    private function _pairs($was, $now, $ptr)
    {
        $pairs = [];
        foreach ((array)$was as $key => $value) {
            $at = $ptr . '/' . str_replace(['~', '/'], ['~0', '~1'], (string)$key);
            if (!$now instanceof \stdClass || !property_exists($now, (string)$key)) {
                $this->_misses[] = "$at: removed";
                continue;
            }
            $pairs[$at] = [$value, $now->{$key}];
        }

        return $pairs;
    }
    /**
     * @param mixed  $was The captured value.
     * @param mixed  $now The current one.
     * @param string $ptr Its JSON pointer.
     *
     * @return void
     */
    private function _same($was, $now, $ptr)
    {
        if (json_encode($was) !== json_encode($now)) {
            $this->_misses[] = "$ptr: " . substr((string)json_encode($was), 0, 120) . ' became ' . substr((string)json_encode($now), 0, 120);
        }
    }
    /**
     * Adds the direction of each component schema that the document uses.
     *
     * @param \stdClass $document The document.
     *
     * @return void
     */
    private function _findDirections(\stdClass $document)
    {
        $visit = function ($node, $direction) use (&$visit, $document) {
            if (!is_array($node) && !$node instanceof \stdClass) {
                return;
            }
            $ref = $node instanceof \stdClass ? ($node->{'$ref'} ?? null) : null;
            if (is_string($ref) && 0 === strpos($ref, '#/components/')) {
                list(, , $kind, $name) = explode('/', $ref, 4);
                if ('schemas' === $kind) {
                    $known = $this->_directions[$name] ?? 0;
                    if (($known | $direction) === $known) {
                        return;
                    }
                    $this->_directions[$name] = $known | $direction;
                }
                $visit($document->components->{$kind}->{$name} ?? null, $direction);
            }
            foreach ((array)$node as $value) {
                $visit($value, $direction);
            }
        };
        foreach (['paths' => self::REQUEST, 'webhooks' => self::ANSWER] as $root => $direction) {
            foreach ((array)($document->{$root} ?? null) as $item) {
                foreach ((array)$item as $operation) {
                    $visit($operation->parameters ?? null, $direction);
                    $visit($operation->requestBody ?? null, $direction);
                    $visit($operation->responses ?? null, self::ANSWER);
                }
            }
        }
    }
}
