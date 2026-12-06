<?php

namespace App\Services;

use App\Http\Controllers\TrackingController;
use App\Support\Base64Url;
use Illuminate\Support\Facades\URL;

class EmailTemplateService
{
    /**
     * Replaces placeholders and processes conditional blocks in a template string.
     *
     * Placeholder syntax: [[ variable_name ]]
     * Conditional syntax:
     *   [[ IF variable_name == 'some_string' ]]...[[ ENDIF ]]
     *   [[ IF variable_name != 'some_string' ]]...[[ ENDIF ]]
     *   [[ IF variable_name == 123 ]]...[[ ENDIF ]]
     *   [[ IF variable_name != 123 ]]...[[ ENDIF ]]
     *   [[ IF variable_name ]]...[[ ENDIF ]] (checks for truthiness)
     *
     * String literals in conditions can contain escaped quotes (e.g., 'O\'Malley').
     * Nested conditionals and placeholders are supported.
     *
     * Set $escapeHtml to true when the result is HTML (e-mail body, PDF templates):
     * CSV values are then HTML-escaped, so a cell such as "<img src=...>" is shown
     * as text instead of being injected into the e-mail or PDF. Leave it false for
     * plain-text values (addresses, subject, file names).
     *
     * @param string $template The template string containing placeholders.
     * @param array $data Associative array of data (key = placeholder name, value = replacement value).
     * @param bool $escapeHtml Whether to HTML-escape substituted values.
     * @return string The processed template string.
     */
    public function replacePlaceholders(string $template, array $data, bool $escapeHtml = false): string
    {
        // First, process all conditional blocks.
        // The callbacks for conditionals will recursively call this method for their content,
        // ensuring nested structures and placeholders within resolved blocks are processed.
        $template = $this->processConditionalLogic($template, $data, $escapeHtml);

        // After conditionals are resolved, process any remaining simple placeholders.
        return $this->processSimplePlaceholders($template, $data, $escapeHtml);
    }

    /**
     * Processes conditional blocks like [[ IF ... ]] ... [[ ENDIF ]].
     */
    private function processConditionalLogic(string $template, array $data, bool $escapeHtml): string
    {
        // Process conditions with string literals: [[ IF variable == 'value' ]] or [[ IF variable != 'value' ]]
        // Regex handles escaped single quotes in the string literal (e.g., 'O\'Malley').
        $template = preg_replace_callback(
            '/\[\[\s*IF\s+([a-zA-Z0-9_]+)\s*(==|!=)\s*\'((?:\\\\\'|[^\'])*)\'\s*\]\](.*?)\[\[\s*ENDIF\s*\]\]/s',
            function ($matches) use ($data, $escapeHtml) {
                $key = $matches[1];
                $operator = $matches[2];
                $valueToCompare = stripslashes($matches[3]); // Handle escaped quotes
                $content = $matches[4];

                $conditionMet = false;
                if (array_key_exists($key, $data)) {
                    if ($operator === '==') {
                        $conditionMet = ((string) $data[$key] === $valueToCompare);
                    } elseif ($operator === '!=') {
                        $conditionMet = ((string) $data[$key] !== $valueToCompare);
                    }
                } elseif ($operator === '!=') { // Key not set, so it's '!=' to any specific string value
                    $conditionMet = true;
                }

                return $conditionMet ? $this->replacePlaceholders($content, $data, $escapeHtml) : '';
            },
            $template
        );

        // Process conditions with numeric literals: [[ IF variable == 123 ]] or [[ IF variable != 123 ]]
        $template = preg_replace_callback(
            '/\[\[\s*IF\s+([a-zA-Z0-9_]+)\s*(==|!=)\s*([0-9]+(?:\.[0-9]+)?)\s*\]\](.*?)\[\[\s*ENDIF\s*\]\]/s',
            function ($matches) use ($data, $escapeHtml) {
                $key = $matches[1];
                $operator = $matches[2];
                $numericValueToCompare = $matches[3];
                $content = $matches[4];

                $conditionMet = false;
                if (array_key_exists($key, $data) && is_numeric($data[$key])) {
                    if ($operator === '==') {
                        $conditionMet = ((float) $data[$key] == (float) $numericValueToCompare);
                    } elseif ($operator === '!=') {
                        $conditionMet = ((float) $data[$key] != (float) $numericValueToCompare);
                    }
                } elseif ($operator === '!=') { // Key not set or not numeric, considered '!=' to a number
                    $conditionMet = true;
                }

                return $conditionMet ? $this->replacePlaceholders($content, $data, $escapeHtml) : '';
            },
            $template
        );

        // Process truthiness check: [[ IF variable ]]
        return preg_replace_callback(
            '/\[\[\s*IF\s+([a-zA-Z0-9_]+)\s*\]\](.*?)\[\[\s*ENDIF\s*\]\]/s',
            function ($matches) use ($data, $escapeHtml) {
                $key = $matches[1];
                $content = $matches[2];

                return ! empty($data[$key]) ? $this->replacePlaceholders($content, $data, $escapeHtml) : '';
            },
            $template
        );
    }

    /**
     * Replaces simple placeholders like [[ variable_name ]].
     */
    private function processSimplePlaceholders(string $template, array $data, bool $escapeHtml): string
    {
        return preg_replace_callback(
            '/\[\[\s*([a-zA-Z0-9_]+)\s*\]\]/',
            function ($matches) use ($data, $escapeHtml) {
                $key = $matches[1];
                if (! array_key_exists($key, $data)) {
                    return $matches[0]; // Return original placeholder if key not found
                }

                $value = (string) $data[$key]; // Cast to string to handle null or other types

                return $escapeHtml ? htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : $value;
            },
            $template
        );
    }

    /**
     * Appends a tracking pixel to the e-mail body.
     *
     * The pixel URL is signed, so tracking events cannot be forged for other
     * batches or recipients.
     */
    public function embedTrackingPixel(string $body, int $batchId, string $recipientIdentifier): string
    {
        if (! config('app.email_tracking_enabled')) {
            return $body;
        }

        $trackingUrl = URL::signedRoute('tracking.open', [
            'batchId' => $batchId,
            'encodedRecipientIdentifier' => Base64Url::encode($recipientIdentifier),
        ]);

        $pixelHtml = '<img src="'.e($trackingUrl).'" width="1" height="1" alt="" style="display:none;"/>';

        // Put it just before </body> if there is one, otherwise at the end.
        if (str_contains($body, '</body>')) {
            return str_replace('</body>', $pixelHtml.'</body>', $body);
        }

        return $body.$pixelHtml;
    }

    /**
     * Rewrites http(s) links in the e-mail body to go through the signed click-tracking route.
     */
    public function rewriteLinks(string $body, int $batchId, string $recipientIdentifier): string
    {
        if (! config('app.email_tracking_enabled')) {
            return $body;
        }

        $encodedRecipient = Base64Url::encode($recipientIdentifier);

        return preg_replace_callback('/(<a\s+(?:[^>]*?\s+)?href=")([^"]*)(")/i', function (array $matches) use ($batchId, $encodedRecipient) {
            // The attribute value is HTML-encoded (e.g. &amp;); track the real URL.
            $originalUrl = html_entity_decode($matches[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');

            // Leave mailto:, tel:, anchors and anything else that is not an absolute http(s) URL alone.
            if (! TrackingController::isSafeRedirectUrl($originalUrl)) {
                return $matches[0];
            }

            $trackingUrl = URL::signedRoute('tracking.click', [
                'batchId' => $batchId,
                'encodedRecipientIdentifier' => $encodedRecipient,
                'encodedUrl' => Base64Url::encode($originalUrl),
            ]);

            return $matches[1].e($trackingUrl).$matches[3];
        }, $body) ?? $body;
    }
}
