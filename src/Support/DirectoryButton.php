<?php

namespace Iquesters\Community\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Route;
use Iquesters\Foundation\Support\PublicSite;
use Iquesters\Organisation\Models\Organisation;

/** "Directory" on an organisation's public page (organisation module's PublicPage): its approved members only. */
final class DirectoryButton
{
    /** @return array{label: string, url: string, icon: string, variant: string}|null */
    public static function for(Organisation $organisation, ?Authenticatable $user): ?array
    {
        if (! Route::has('community.directory') || ! CommunityAccess::approvedMembership($user, (int) $organisation->id)) {
            return null;
        }

        return [
            'label' => 'Directory',
            'url' => PublicSite::route('community.directory', ['organisation' => $organisation->uid]),
            'icon' => 'fa-address-book',
            'variant' => 'outline',
        ];
    }
}
