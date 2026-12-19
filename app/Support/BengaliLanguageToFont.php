<?php

namespace App\Support;

use Mpdf\Language\LanguageToFont;

class BengaliLanguageToFont extends LanguageToFont
{
    /**
     * Route Bengali/Bangla script runs to Noto Sans Bengali (Regular + Bold with OTL)
     * while keeping English/Latin text on the default clean sans font (DejaVu Sans).
     *
     * @return array{0: bool, 1: string}
     */
    public function getLanguageOptions($llcc, $adobeCJK)
    {
        $tags = explode('-', strtolower((string) $llcc));
        $lang = $tags[0] ?? '';
        $script = (isset($tags[1]) && strlen($tags[1]) === 4) ? $tags[1] : '';

        if (in_array($lang, ['bn', 'ben'], true) || $script === 'beng') {
            return [false, 'notosansbengali'];
        }

        return parent::getLanguageOptions($llcc, $adobeCJK);
    }
}
