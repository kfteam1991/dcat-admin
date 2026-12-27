<?php

namespace Dcat\Admin\Grid\Displayers;

use Dcat\Admin\Support\Helper;

class Link extends AbstractDisplayer
{
    public function display($href = '', $target = '_blank')
    {
        if ($href instanceof \Closure) {
            $href = $href->bindTo($this->row);

            $href = call_user_func($href, $this->value);
        } else {
            $href = $href ?: $this->value;
        }

        $href = Helper::escapeHtml(Helper::safeUrl($href));
        $target = Helper::escapeHtml($target);
        $text = Helper::escapeHtml($this->value);

        return "<a href='$href' target='$target'>{$text}</a>";
    }
}
