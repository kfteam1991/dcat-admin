<?php

namespace Dcat\Admin\Grid\Displayers;

use Dcat\Admin\Support\Helper;

class Button extends AbstractDisplayer
{
    public function display($style = 'primary')
    {
        $style = collect((array) $style)->map(function ($style) {
            return 'btn-'.$style;
        })->implode(' ');

        $style = Helper::escapeHtml($style);
        $text = Helper::escapeHtml($this->value);

        return "<span class='btn btn-sm $style'>{$text}</span>";
    }
}
