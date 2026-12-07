<?php

namespace App\Filament;

use App\Models\User;
use Filament\AvatarProviders\Contracts\AvatarProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Facades\FilamentColor;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * Initials on a square, drawn here rather than fetched.
 *
 * Filament's own default builds a URL at ui-avatars.com, which makes every
 * admin page render depend on a third party being reachable. On a network that
 * is not allowed to reach it — CI, an offline machine, this project's cloud
 * sandbox — the avatar breaks and `composer shot` reports a failed request on
 * every admin screen, none of which is about the screen. Same bargain as the
 * fonts in resources/css/fonts.css: the app should not need the internet to
 * look right.
 *
 * The initials come from User::initials(), which the sidebar already uses, so
 * the panel and the app cannot disagree about what a person's initials are. An
 * earlier version of this file reimplemented them — copied out of Filament's
 * provider — and the two spellings drifted immediately: one took every word and
 * kept its case, this one took two and upper-cased them.
 *
 * The two colours come from the panel's own palette rather than being written
 * down here, so changing ->colors() in AdminPanelProvider changes these too and
 * the design system stays the single source. That is also why this file needs
 * no exemption in scripts/guard.sh.
 */
class InitialsAvatarProvider implements AvatarProvider
{
    public function get(Model|Authenticatable $record): string
    {
        $initials = $record instanceof User ? $record->initials() : '';

        $background = Color::convertToHex(FilamentColor::getColor('gray')[950] ?? Color::Gray[950]);
        $foreground = Color::convertToHex(FilamentColor::getColor('gray')[50] ?? Color::Gray[50]);

        // No font-family: an SVG in a data: URI is an isolated document with no
        // access to the page's @font-face rules, so naming Public Sans here
        // would resolve to nothing and quietly fall back anyway. The generic
        // family is the honest spelling, and it keeps a font name out of a file
        // that is not tokens.css.
        //
        // dominant-baseline rather than a nudged y: it centres the same way
        // whatever the viewer's sans-serif turns out to be.
        $svg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100" role="img" aria-label="{$initials}">
                <rect width="100" height="100" fill="{$background}"/>
                <text x="50" y="50" fill="{$foreground}" font-family="sans-serif"
                      font-size="42" font-weight="600" text-anchor="middle"
                      dominant-baseline="central">{$initials}</text>
            </svg>
            SVG;

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
