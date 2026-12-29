<?php

namespace PhacoShare\Laravel;

use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Throwable;

/** Parle à PhacoShare, avec la clé. La clé ne sort jamais d'ici. */
final class Api
{
    public function __construct(
        private Http $http,
        private Cache $cache,
        #[\SensitiveParameter] private ?string $cle,
        private string $adresse,
        private int $secours,
    ) {}

    public function appeler(string $methode, string $chemin, array $corps = []): array
    {
        if (! $this->cle) {
            throw new Refus(401, 'unauthorized', 'PhacoShare : il manque PHACO_CLE dans le fichier .env.');
        }
        try {
            $r = $this->http->withToken($this->cle)->acceptJson()->connectTimeout(3)->timeout(8)->withoutRedirecting()
                ->send($methode, rtrim($this->adresse, '/').'/v1/'.$chemin, $corps ? ['json' => $corps] : []);
        } catch (ConnectionException) {
            throw new Refus(0, 'unavailable');
        }
        $json = $r->json();
        if ($r->successful() && is_array($json)) {
            return $json;
        }
        // Une réponse qui ne vient pas de l'API (page d'erreur de l'hébergeur, redirection) est une panne.
        $motif = is_array($json) ? data_get($json, 'error.code') : null;

        throw new Refus($motif ? $r->status() : 502, $motif ?: 'unavailable', (string) data_get($json, 'error.message', ''));
    }

    /**
     * Une question sur un accès, avec la mémoire de secours. Elle ne sert jamais tant que PhacoShare répond :
     * un accès coupé se ferme dès la demande suivante.
     *
     * @param  callable(array): bool  $oui  la réponse ouvre-t-elle quelque chose ?
     */
    public function demander(string $chemin, array $corps, callable $oui): array
    {
        $cle = 'phacoshare:acces:'.$this->cache->get('phacoshare:generation', 0).':'.hash('sha256', $chemin.json_encode($corps).$this->cle);
        $souvenir = fn () => $this->secours > 0 ? $this->cache->get($cle) : null;

        // Pendant la panne, on ne fait pas attendre chaque page.
        if ($this->cache->get('phacoshare:panne') && is_array($r = $souvenir())) {
            return $r;
        }
        try {
            $r = $this->appeler('POST', $chemin, $corps);
        } catch (Refus $e) {
            if (! $e->panne()) {
                $this->cache->forget($cle);
                throw $e;
            }
            $this->cache->put('phacoshare:panne', true, 15);
            if (is_array($r = $souvenir())) {
                return $r;
            }
            throw $e;
        }
        if ($oui($r) && $this->secours > 0) {
            $this->cache->put($cle, $r, $this->secours * 60);
        } else {
            $this->cache->forget($cle);
        }

        return $r;
    }

    /** Un accès vient d'être coupé depuis cette appli : la mémoire de secours repart de zéro. */
    public function oublier(): void
    {
        $this->cache->forever('phacoshare:generation', bin2hex(random_bytes(8)));
    }

    /** Pour le journal et les compteurs : une fois la page envoyée, au plus une fois par $secondes, et sans jamais gêner personne. */
    public function signaler(string $chemin, array $corps, int $secondes): void
    {
        app()->terminating(function () use ($chemin, $corps, $secondes) {
            try {
                if ($this->cache->add('phacoshare:dit:'.hash('sha256', $chemin.json_encode($corps)), true, $secondes)) {
                    $this->appeler('POST', $chemin, $corps);
                }
            } catch (Throwable) {
            }
        });
    }
}
