<?php

namespace App\Providers;

use App\Services\Matrix\Scan\LocalHashListScanProvider;
use App\Services\Matrix\Scan\MediaScanProvider;
use App\Services\Matrix\Translation\LocalStubTranslationProvider;
use App\Services\Matrix\Translation\TranslationProvider;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Lane atlas-boot (W-0718): one settings reader per request, so a saved map background is read back
        // by every holder of the reader in the same request cycle.
        $this->app->scoped(\App\Services\Atlas\AtlasSettings::class);
        // Lane wi-voice-state-card: the record an assistant turn made, one holder per request.
        $this->app->scoped(\App\Services\Assistant\TurnResult::class);
        // W-1110: a counted text with the count 0 does not begin with a blank.
        $this->app->extend('translator', function ($translator) {
            $translator->setSelector(new \App\Support\CountedTextSelector);

            return $translator;
        });

        // W-0498: the certificate service for own domains, chosen by cga.own_domains.acme.provider.
        // "none" saves each request and makes no outside call.
        $this->app->bind(\App\Services\Credentials\Domains\AcmeProcess::class, \App\Services\Credentials\Domains\SystemAcmeProcess::class);
        $this->app->bind(\App\Services\Credentials\Domains\CertificateIssuer::class, fn ($app) => match ((string) config('cga.own_domains.acme.provider', 'none')) {
            'lego' => $app->make(\App\Services\Credentials\Domains\LegoCertificateIssuer::class),
            'local_test' => $app->make(\App\Services\Credentials\Domains\LocalTestIssuer::class),
            default => new \App\Services\Credentials\Domains\NoAcmeIssuer,
        });

        // M-S media-scan seam (K3-I.4): the default provider is the fully-offline local hash list (the
        // privacy rail). An operator swaps in a cloud / IWF-NCMEC provider by re-binding this interface.
        $this->app->bind(MediaScanProvider::class, LocalHashListScanProvider::class);

        // K3-K translation seam: the default is the fully-offline local stub (isCloud()=false), so a
        // fresh instance translates with NO third party and NO rail exception. An operator may bind a
        // cloud provider — the TranslationGate's privacy rail still forbids it on private rooms.
        $this->app->bind(TranslationProvider::class, LocalStubTranslationProvider::class);

        // W-0516, W-0522, W-0525 - the assistant permission check always gets its five parts: the person's choices,
        // the node kits, the role derivation, the households and the tool catalog. Its constructor lets a unit test leave
        // the last four out, and the container gives a parameter with a default its default. So it is built here.
        $this->app->bind(\App\Services\Assistant\AssistantAccess::class, fn ($app) => new \App\Services\Assistant\AssistantAccess(
            $app->make(\App\Services\Node\NodeChoices::class),
            $app->make(\App\Services\Node\NodeKits::class),
            $app->make(\App\Domain\Engine\Contracts\ResolvesRoles::class),
            $app->make(\App\Services\Household\Households::class),
            $app->make(\App\Services\Assistant\ToolCatalog::class),
            // W-0522 - the datastore policy of a household or an organization.
            $app->make(\App\Services\Assistant\StorePolicy::class),
        ));

        // W-0608 - what the assistant asks about a person's locked area. The default reads the table locked_items
        // when it exists. The part that owns the lock binds its own answer here. The turn mark lives for one request.
        $this->app->bindIf(\App\Contracts\LockedItems::class, \App\Services\Assistant\Locked\AreaLockedItems::class);
        $this->app->scoped(\App\Services\Assistant\Locked\LockedTurn::class);
        // W-0517 - the shared stores the assistant read in the turn being answered. The marks live for one request.
        $this->app->scoped(\App\Services\Assistant\Memory\StoreTurn::class);

        // W-0519 - the node-level model key. The assistant asks this interface; a keyset can take it over.
        $this->app->singleton(\App\Services\Assistant\NodeAssistant::class);
        $this->app->bind(\App\Services\Assistant\NodeModelKey::class, fn ($app) => $app->make(\App\Services\Assistant\NodeAssistant::class));

        // W-0554 - sound output to a speaker. The one implementation uses the services a person connected. Tests bind a fake here.
        $this->app->bind(\App\Services\Media\SpeakerOutput::class, \App\Services\Media\ConnectorSpeakerOutput::class);

        // W-0564 - the runner that starts the owner's coding agent program. Tests bind a fake here.
        // Lane wb-agent: in a container with the box service set, the program runs on the host through that service.
        $this->app->bind(\App\Services\Assistant\Brain\AgentProcess::class, fn ($app) => $app->make(\App\Services\Assistant\Brain\HostBridge::class)->available()
            ? $app->make(\App\Services\Assistant\Brain\BridgeAgentProcess::class)
            : $app->make(\App\Services\Assistant\Brain\HostAgentProcess::class));

        // W-0546 - the way a message reaches a person on another node: the signed node channel, under a peer link. Tests bind a fake here.
        $this->app->bind(\App\Services\Messages\MessageTransport::class, \App\Services\Messages\PeerLinkTransport::class);
        // W-0547 - a spoken text is held on the person's telephone channel. A person with no channel hears that texts are not set up.
        $this->app->bind(\App\Services\Texts\TextProvider::class, \App\Services\Outside\OutsideTextProvider::class);
        // Lane twilio-calls (W-0547) - phone and email threads with people who have no node appear in the one list of conversations.
        $this->app->tag([\App\Services\Outside\OutsideThreadSource::class], 'messages.thread_sources');
        // W-1118 - the chats of WhatsApp, Signal, Telegram and Discord that a bridge brings in stand in the same list.
        $this->app->tag([\App\Services\Matrix\Bridges\BridgeThreadSource::class], 'messages.thread_sources');
        // Lane media-worker (W-0633) - the one runner of outside media programs (ffmpeg, ffprobe). Tests bind FakeMediaRunner here.
        $this->app->bind(\App\Services\Media\Worker\MediaRunner::class, \App\Services\Media\Worker\ProcessMediaRunner::class);
        // Lane media (W-0646): the PDF file of a pitch deck comes from the built-in writer. It needs no outside program.
        $this->app->bind(\App\Services\Media\Decks\DeckPdfWriter::class, \App\Services\Media\Decks\BuiltInDeckPdf::class);
        // Lane improve-lab (W-0553, W-0564) - the one way the change lab reaches host-admin/box_admin.py. Tests bind a fake here.
        $this->app->bindIf(\App\Services\Admin\Lab\BoxAdmin::class, \App\Services\Admin\Lab\HostBoxAdmin::class);
        // W-1111: the working copies of the change requests, through the same program.
        $this->app->bindIf(\App\Services\Admin\Code\CodeBox::class, \App\Services\Admin\Code\HostCodeBox::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Wave R: a validation sentence names its field in the language of the reader.
        \Illuminate\Support\Facades\Validator::resolver(fn ($translator, array $data, array $rules, array $messages, array $attributes) => new \App\Support\ReaderValidator($translator, $data, $rules, $messages, $attributes));

        // W-0666 (one sign-in): the operator guard reads the person signed in at /login.
        \Illuminate\Support\Facades\Auth::extend('node-operator', fn ($app) => new \App\Auth\NodeOperatorGuard($app['auth']));

        // W-1043: every box template installs and updates with "php artisan migrate". At the end of
        // each run forward the box makes the two community organizations it carries, when missing.
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\MigrationsEnded::class, function (\Illuminate\Database\Events\MigrationsEnded $event): void {
            if ($event->method === 'up') {
                app(\App\Services\Node\TemplateOrganizations::class)->ensureQuietly();
            }
        });
    }
}
