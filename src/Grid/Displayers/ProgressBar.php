<?php

namespace Dcat\Admin\Grid\Displayers;

class ProgressBar extends AbstractDisplayer
{
    public function display($style = 'primary', $size = 'sm', $max = 100)
    {
        $style = collect((array) $style)->map(function ($style) {
            return 'progress-bar-'.$style;
        })->implode(' ');
        $style = htmlspecialchars($style, ENT_QUOTES, 'UTF-8');
        $value = is_numeric($this->value) ? (float) $this->value : 0;
        $max = is_numeric($max) ? (float) $max : 100;

        return <<<EOT
<div class="shadow-100 progress $style">
  <div class="progress-bar" role="progressbar" aria-valuenow="{$value}" aria-valuemin="0" aria-valuemax="{$max}" style="width:{$value}%"></div>
</div>
EOT;
    }
}
