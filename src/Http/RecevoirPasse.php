<?php

namespace PhacoShare\Laravel\Http;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use PhacoShare\Laravel\PhacoShare;

/** Un invité arrive avec ?phaco=... : le passe quitte l'adresse et va dans sa session. */
final class RecevoirPasse
{
    public function __construct(private PhacoShare $phaco) {}

    public function handle(Request $request, Closure $next)
    {
        $passe = $request->query('phaco');
        if ($request->isMethod('GET') && is_string($passe) && $request->hasSession() && preg_match('/^ph[lv]_[\w-]{10,200}$/', $passe)) {
            $this->phaco->user();       // d'abord « se souvenir de moi » : cette connexion-là ne doit pas effacer le passe
            $request->session()->put('phacoshare.passe', $passe);

            return redirect($request->fullUrlWithoutQuery('phaco'))->withHeaders(['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer']);
        }

        $reponse = $next($request);

        // Une page réservée aux comptes : l'invité retourne à ce qui est partagé avec lui.
        if (($reponse->exception ?? null) instanceof AuthenticationException && $request->isMethod('GET') && ! $request->expectsJson() && $this->phaco->passe() && $la = $this->phaco->premiereAdresse()) {
            if (collect($request->route()?->gatherMiddleware())->contains(fn ($m) => is_string($m) && str_starts_with($m, 'phacoshare:'))) {
                Log::warning('PhacoShare : la route « '.$request->path().' » demande encore une connexion, donc l’invité ne peut pas entrer. Ajoute ->withoutMiddleware(\'auth\') : « phacoshare:... » s’en occupe pour les autres.');
            } elseif (rtrim($la, '/') !== rtrim($request->url(), '/')) {
                return redirect($la);
            }
        }

        return $reponse;
    }
}
