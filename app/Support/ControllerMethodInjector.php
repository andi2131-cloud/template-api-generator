<?php

namespace App\Support;

use InvalidArgumentException;

class ControllerMethodInjector
{
    /**
     * Add methods immediately before the class closing brace without replacing existing methods.
     *
     * @param  array<string, string>  $methods
     */
    public function inject(string $source, array $methods): string
    {
        $class = $this->classDetails($source);

        if ($class === null) {
            throw new InvalidArgumentException('File controller tidak memiliki class yang valid.');
        }

        $existingMethods = array_map('strtolower', $this->methodNames($source));

        foreach (array_keys($methods) as $method) {
            if (in_array(strtolower($method), $existingMethods, true)) {
                throw new InvalidArgumentException("Method {$method} sudah tersedia di controller.");
            }
        }

        $methodSource = implode("\n\n", array_map('rtrim', array_values($methods)));

        return substr($source, 0, $class['closing_offset'])
            ."\n\n{$methodSource}\n"
            .substr($source, $class['closing_offset']);
    }

    public function removeGeneratedMethods(string $source, string $feature): string
    {
        $pattern = '/^[ \t]*\/\/ make:fitur-api:method: '.preg_quote($feature, '/').'::([A-Za-z_][A-Za-z0-9_]*)[ \t]*\R/m';

        if (! preg_match_all($pattern, $source, $matches, PREG_OFFSET_CAPTURE)) {
            return $source;
        }

        $tokens = token_get_all($source, TOKEN_PARSE);
        $offsets = [];
        $offset = 0;

        foreach ($tokens as $index => $token) {
            $offsets[$index] = $offset;
            $offset += strlen(is_array($token) ? $token[1] : $token);
        }

        $ranges = [];

        foreach ($matches[0] as $index => [$marker, $markerOffset]) {
            $method = $matches[1][$index][0];
            $afterMarker = $markerOffset + strlen($marker);
            $functionIndex = null;

            foreach ($tokens as $tokenIndex => $token) {
                if (! is_array($token) || $token[0] !== T_FUNCTION || $offsets[$tokenIndex] < $afterMarker) {
                    continue;
                }

                for ($next = $tokenIndex + 1; isset($tokens[$next]); $next++) {
                    if (is_array($tokens[$next]) && $tokens[$next][0] === T_STRING) {
                        if ($tokens[$next][1] === $method) {
                            $functionIndex = $tokenIndex;
                        }

                        break;
                    }
                }

                break;
            }

            if ($functionIndex === null) {
                continue;
            }

            $openingIndex = null;

            for ($next = $functionIndex + 1; isset($tokens[$next]); $next++) {
                if ($tokens[$next] === '{') {
                    $openingIndex = $next;

                    break;
                }
            }

            if ($openingIndex === null) {
                continue;
            }

            $depth = 0;
            $closingIndex = null;

            for ($next = $openingIndex; isset($tokens[$next]); $next++) {
                $text = is_array($tokens[$next]) ? $tokens[$next][1] : $tokens[$next];

                if ($text === '{') {
                    $depth++;
                } elseif ($text === '}') {
                    $depth--;

                    if ($depth === 0) {
                        $closingIndex = $next;

                        break;
                    }
                }
            }

            if ($closingIndex !== null) {
                $end = $offsets[$closingIndex] + strlen(is_array($tokens[$closingIndex]) ? $tokens[$closingIndex][1] : $tokens[$closingIndex]);

                if (($source[$end] ?? '') === "\n") {
                    $end++;
                }

                $ranges[] = [$markerOffset, $end];
            }
        }

        usort($ranges, fn (array $left, array $right): int => $right[0] <=> $left[0]);

        foreach ($ranges as [$start, $end]) {
            $source = substr($source, 0, $start).substr($source, $end);
        }

        return preg_replace('/\n{3,}/', "\n\n", $source) ?? $source;
    }

    /**
     * Remove untagged methods from a legacy generated route block by adding temporary ownership markers.
     *
     * @param  array<int, string>  $methods
     */
    public function removeMethods(string $source, string $feature, array $methods): string
    {
        $methods = array_fill_keys(array_map('strtolower', $methods), true);
        $tokens = token_get_all($source, TOKEN_PARSE);
        $offsets = [];
        $offset = 0;

        foreach ($tokens as $index => $token) {
            $offsets[$index] = $offset;
            $offset += strlen(is_array($token) ? $token[1] : $token);
        }

        $insertions = [];

        foreach ($tokens as $index => $token) {
            if (! is_array($token) || $token[0] !== T_FUNCTION) {
                continue;
            }

            $method = null;

            for ($next = $index + 1; isset($tokens[$next]); $next++) {
                if (is_array($tokens[$next]) && $tokens[$next][0] === T_STRING) {
                    $method = $tokens[$next][1];

                    break;
                }
            }

            if ($method === null || ! isset($methods[strtolower($method)])) {
                continue;
            }

            $visibilityIndex = $index - 1;

            while ($visibilityIndex >= 0 && is_array($tokens[$visibilityIndex])
                && in_array($tokens[$visibilityIndex][0], [T_WHITESPACE, T_FINAL, T_STATIC], true)) {
                $visibilityIndex--;
            }

            if ($visibilityIndex < 0 || ! is_array($tokens[$visibilityIndex]) || $tokens[$visibilityIndex][0] !== T_PUBLIC) {
                continue;
            }

            $visibilityOffset = $offsets[$visibilityIndex];
            $lineStart = strrpos(substr($source, 0, $visibilityOffset), "\n");
            $lineStart = $lineStart === false ? 0 : $lineStart + 1;
            $indent = substr($source, $lineStart, $visibilityOffset - $lineStart);

            $markerPattern = '/^[ \t]*\/\/ make:fitur-api:method: '.preg_quote($feature, '/').'::'.preg_quote($method, '/').'[^\n]*$/m';

            if (trim($indent) !== '' || preg_match($markerPattern, $source)) {
                continue;
            }

            $insertions[$lineStart] = $indent.'// make:fitur-api:method: '.$feature.'::'.$method."\n";
        }

        krsort($insertions);

        foreach ($insertions as $position => $marker) {
            $source = substr($source, 0, $position).$marker.substr($source, $position);
        }

        return $this->removeGeneratedMethods($source, $feature);
    }

    public function ensureApiResponseTrait(string $source): string
    {
        $class = $this->classDetails($source);

        if ($class === null) {
            throw new InvalidArgumentException('File controller tidak memiliki class yang valid.');
        }

        $classBody = substr($source, $class['opening_offset'] + 1, $class['closing_offset'] - $class['opening_offset'] - 1);

        if (preg_match('/\buse\s+(?:\\\\?App\\\\Traits\\\\ApiResponse|ApiResponse)(?:\s+as\s+\w+)?\s*;/', $classBody)) {
            return $source;
        }

        return substr_replace($source, "\n    use \\App\\Traits\\ApiResponse;\n", $class['opening_offset'] + 1, 0);
    }

    /**
     * @return array<int, string>
     */
    public function methodNames(string $source): array
    {
        $class = $this->classDetails($source);

        if ($class === null) {
            return [];
        }

        $names = [];
        $depth = 1;

        foreach (array_slice($class['tokens'], $class['opening_index'] + 1, $class['closing_index'] - $class['opening_index'] - 1) as $index => $token) {
            $text = is_array($token) ? $token[1] : $token;
            $id = is_array($token) ? $token[0] : null;

            if ($id === T_FUNCTION && $depth === 1) {
                for ($next = $index + 1; isset($class['tokens'][$class['opening_index'] + 1 + $next]); $next++) {
                    $candidate = $class['tokens'][$class['opening_index'] + 1 + $next];

                    if (is_array($candidate) && $candidate[0] === T_STRING) {
                        $names[] = $candidate[1];

                        break;
                    }

                    if ($candidate === '(') {
                        break;
                    }
                }
            }

            if ($text === '{') {
                $depth++;
            } elseif ($text === '}') {
                $depth--;
            }
        }

        return $names;
    }

    public function className(string $source): ?string
    {
        $tokens = token_get_all($source, TOKEN_PARSE);
        $namespace = '';
        $className = null;

        foreach ($tokens as $index => $token) {
            if (! is_array($token)) {
                continue;
            }

            if ($token[0] === T_NAMESPACE) {
                $namespace = '';

                for ($next = $index + 1; isset($tokens[$next]); $next++) {
                    $part = $tokens[$next];

                    if ($part === ';' || $part === '{') {
                        break;
                    }

                    if (is_array($part) && in_array($part[0], [T_STRING, T_NAME_QUALIFIED, T_NS_SEPARATOR], true)) {
                        $namespace .= $part[1];
                    }
                }
            }

            if ($token[0] === T_CLASS && $this->previousSignificantToken($tokens, $index) !== T_NEW) {
                for ($next = $index + 1; isset($tokens[$next]); $next++) {
                    $part = $tokens[$next];

                    if (is_array($part) && $part[0] === T_STRING) {
                        $className = $part[1];

                        break 2;
                    }

                    if ($part === '{') {
                        break;
                    }
                }
            }
        }

        if ($className === null) {
            return null;
        }

        return $namespace === '' ? $className : $namespace.'\\'.$className;
    }

    /**
     * @return array{tokens: array<int, array{0: int, 1: string, 2: int}|string>, opening_index: int, opening_offset: int, closing_index: int, closing_offset: int}|null
     */
    private function classDetails(string $source): ?array
    {
        $tokens = token_get_all($source, TOKEN_PARSE);
        $classFound = false;
        $openingIndex = null;
        $openingOffset = null;
        $closingIndex = null;
        $closingOffset = null;
        $depth = 0;
        $offset = 0;

        foreach ($tokens as $index => $token) {
            $text = is_array($token) ? $token[1] : $token;
            $id = is_array($token) ? $token[0] : null;

            if (! $classFound && $id === T_CLASS && $this->previousSignificantToken($tokens, $index) !== T_NEW) {
                $classFound = true;
            } elseif ($classFound && $openingIndex === null && $text === '{') {
                $openingIndex = $index;
                $openingOffset = $offset;
                $depth = 1;
            } elseif ($openingIndex !== null) {
                if ($text === '{') {
                    $depth++;
                } elseif ($text === '}') {
                    $depth--;

                    if ($depth === 0) {
                        $closingIndex = $index;
                        $closingOffset = $offset;

                        break;
                    }
                }
            }

            $offset += strlen($text);
        }

        if ($openingIndex === null || $openingOffset === null || $closingIndex === null || $closingOffset === null) {
            return null;
        }

        return [
            'tokens' => $tokens,
            'opening_index' => $openingIndex,
            'opening_offset' => $openingOffset,
            'closing_index' => $closingIndex,
            'closing_offset' => $closingOffset,
        ];
    }

    /**
     * @param  array<int, array{0: int, 1: string, 2: int}|string>  $tokens
     */
    private function previousSignificantToken(array $tokens, int $index): ?int
    {
        for ($previous = $index - 1; $previous >= 0; $previous--) {
            $token = $tokens[$previous];

            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return is_array($token) ? $token[0] : null;
        }

        return null;
    }
}
