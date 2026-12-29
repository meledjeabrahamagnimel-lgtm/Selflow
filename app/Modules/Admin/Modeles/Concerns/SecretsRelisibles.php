<?php

namespace App\Modules\Admin\Modeles\Concerns;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Log;

/**
 * Un accès chiffré que ce serveur ne sait plus lire vaut un accès absent
 * (29/12/2026, panne SF-261229-92A35C).
 *
 * Les clés (liaison Comptaflow, FNE, passerelles de paiement) sont chiffrées
 * avec l'APP_KEY du serveur. Une base recopiée d'un serveur à l'autre, ou une
 * APP_KEY changée, les rend illisibles : Laravel lève alors DecryptException
 * à la simple lecture. Valider une facture lisait la clé Comptaflow, et la
 * vente entière s'annulait sur une page de panne.
 *
 * La valeur illisible se lit `null` : la vente s'enregistre, rien ne part avec
 * une clé fausse, et les écrans demandent de refaire la liaison ou de
 * ressaisir l'accès. La valeur stockée n'est jamais effacée : remettre
 * l'ancienne APP_KEY la rend de nouveau lisible. Et on peut la remplacer :
 * Eloquent relit l'ancienne valeur avant d'enregistrer la nouvelle, ce qui
 * empêchait jusqu'ici de réparer depuis l'écran.
 */
trait SecretsRelisibles
{
    /** @var array<string, true> Une seule trace par fiche et par requête. */
    private static array $secretsSignales = [];

    public function fromEncryptedString($value)
    {
        try {
            return parent::fromEncryptedString($value);
        } catch (DecryptException) {
            $fiche = static::class . '#' . $this->getKey();
            if (! isset(self::$secretsSignales[$fiche])) {
                self::$secretsSignales[$fiche] = true;
                Log::warning('Accès chiffré illisible sur ce serveur (APP_KEY différente ?) : ' . $fiche
                    . '. Il est traité comme absent ; à ressaisir.');
            }

            return null;
        }
    }

    /** Une valeur est bien enregistrée, mais ce serveur ne sait pas la lire. */
    public function secretIllisible(string ...$champs): bool
    {
        foreach ($champs as $champ) {
            if (filled($this->getAttributes()[$champ] ?? null) && $this->getAttribute($champ) === null) {
                return true;
            }
        }

        return false;
    }
}
