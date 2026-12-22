<?php

namespace ThemeIsle\WPFullPay\Macros;

use ThemeIsle\WPFullPay\TransactionData\TransactionData;
use ThemeIsle\WPFullPay\Utils;

trait MacroReplacerAddOn {
    /** @var array */
    protected $rawKeyValuePairs;
    /** @var array */
    protected $decoratedKeyValuePairs;
    /** @var TransactionData */
    protected $transactionData;

    public function getRawKeyValuePairs() {
        return $this->rawKeyValuePairs;
    }

    public function getDecoratedKeyValuePairs() {
        return $this->decoratedKeyValuePairs;
    }

    protected function getDecoratedMacroKeys() {
        return array_keys( $this->decoratedKeyValuePairs );
    }

    protected function getDecoratedMacroValues() {
        return array_values( $this->decoratedKeyValuePairs );
    }

    protected function replaceMacrosWithEscape($template, $escapeType ) {
        return str_replace( $this->getDecoratedMacroKeys(), $this->getEscapedMacroValues( $escapeType ), $template );
    }

    /**
     * @param string $escapeType One of the Utils::ESCAPE_TYPE_* values.
     * @return list<string|null>
     */
    private function getEscapedMacroValues( $escapeType ) {
        $escapedValues = [];
        foreach ( $this->getDecoratedMacroValues() as $value ) {
            array_push( $escapedValues, Utils::escape( $value, $escapeType ));
        }

        return $escapedValues;
    }

    public function replaceMacrosWithHtmlEscape( $template ) {
        return $this->replaceMacrosWithEscape( $template, Utils::ESCAPE_TYPE_HTML );
    }

    /**
     * For content that runs its shortcodes after the macros are filled in: a value's brackets show as typed, so a
     * value such as a payer's name never runs a shortcode.
     *
     * @param string $template
     * @return string
     */
    public function replaceMacrosWithHtmlEscapeInShortcodeContent( $template ) {
        $values = str_replace( [ '[', ']' ], [ '&#91;', '&#93;' ], $this->getEscapedMacroValues( Utils::ESCAPE_TYPE_HTML ) );

        return str_replace( $this->getDecoratedMacroKeys(), $values, $template );
    }

    abstract protected function initRawKeyValuePairs();
    abstract protected function initDecoratedKeyValuePairs();
    abstract public static function getMacroKeys();
}
