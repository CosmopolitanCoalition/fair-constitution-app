<?php

namespace App\Services\Ads;

use App\Services\Ads\Senders\LinkedInAds;
use App\Services\Ads\Senders\MetaAds;
use App\Services\Ads\Senders\PinterestAds;
use App\Services\Ads\Senders\RedditAds;

/**
 * W-1114. The services whose connection can promote an own post. A new sender is one line here and an
 * "ads" part in its connector file. A service that cannot do it says why in "ads.none" of its file.
 */
final class AdSenders
{
    /** @var array<string, class-string<AdSender>> */
    public const ALL = ['facebook' => MetaAds::class, 'instagram' => MetaAds::class, 'linkedin' => LinkedInAds::class, 'reddit' => RedditAds::class, 'pinterest' => PinterestAds::class];

    public static function has(string $service): bool
    {
        return isset(self::ALL[$service]);
    }

    public static function make(string $service): AdSender
    {
        return new (self::ALL[$service])($service);
    }
}
