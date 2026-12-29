<?php

namespace App\Modules\Admin\Services;

use App\Modules\Admin\Modeles\Entreprise;
use App\Modules\Admin\Modeles\PortailFneFactureRecue;
use Illuminate\Support\Facades\DB;

/**
 * Les pièces reçues au portail FNE en face des achats de Selflow (29/12/2026).
 *
 * LECTURE SEULE : aucune méthode n'écrit.
 *
 * ## Ce qu'on cherche
 *
 * Jusqu'au 16/12/2026 05:55 (commit b3ad0579), créer un achat relançait le
 * rapprochement de toute l'entreprise, et `rapprochementPropose()` ne
 * regardait que le fournisseur et le jour : les autres factures de ce
 * fournisseur, ce jour-là, s'accrochaient au même achat. Rapprochées, elles
 * quittaient « Factures FNE à intégrer » et leur écriture d'arrivée était
 * annulée, sans qu'aucun achat ne les porte. Une seule est la bonne ; les
 * autres manquent.
 *
 * ## Comment
 *
 * Chaque numéro FNE tombe dans une case et une seule (`ranger()`), si bien que
 * le total des cases est le total du relevé. Un achat est l'entrée d'une pièce
 * quand il porte son numéro (`numero_facture_fournisseur`) ; à défaut, quand il
 * a été saisi à la main et que cette pièce est la seule, ou la plus proche, à
 * s'y rattacher.
 *
 * L'écart de mois entre l'écriture d'arrivée et son annulation est compté à
 * part : c'est un effet de date, ni un manquant ni un doublon.
 */
class ControleAchatsFneService
{
    public const ENTREE   = 'entree';
    public const AVALEE   = 'avalee';
    public const DISPARUE = 'disparue';
    public const AILLEURS = 'ailleurs';
    public const AVOIR    = 'avoir_lie';
    public const ATTENTE  = 'attente';
    public const ECARTEE  = 'ecartee';
    public const AUTRE    = 'autre';

    /** Sorties de la liste sans être entrées dans Selflow. */
    public const MANQUANTES = [self::AVALEE, self::DISPARUE, self::AILLEURS, self::AVOIR];

    /** Deux achats à moins de tant de jours, même fournisseur et même TTC : à comparer. */
    private const JOURS_DU_DOUTE = 31;

    /** @return array<string, mixed> */
    public function controler(Entreprise $entreprise): array
    {
        $achats = $this->achats($entreprise);
        $pieces = $this->pieces($entreprise);
        $rangees = self::ranger($pieces, $achats, (string) $entreprise->ncc);
        $operations = $this->operations($entreprise);
        $dates = array_filter(array_column($pieces, 'date'));

        return [
            'pieces'   => $rangees,
            'doubles'  => self::doubles($rangees, $achats),
            'ecritures' => self::ecritures($rangees, $achats, $operations),
            'du'       => $dates === [] ? null : min($dates),
            'au'       => $dates === [] ? null : max($dates),
            'relevees_deux_fois' => count($pieces) - count($rangees),
            'achats'   => count(array_filter($achats, fn ($a) => $a['facture'])),
        ];
    }

    /**
     * Combien de factures partagent l'achat d'une autre, par entreprise : le
     * signe du défaut, sans l'examen complet.
     *
     * @return array<int, int> entreprise → factures en trop sur un achat
     */
    public function memeSigneAilleurs(): array
    {
        $parEntreprise = [];
        $groupes = DB::table('portail_fne_factures_recues')
            ->where('liste_portail', 'received')->where('subtype', 'normal')->whereNotNull('achat_id')
            ->groupBy('entreprise_id', 'achat_id')->havingRaw('COUNT(DISTINCT reference) > 1')
            ->selectRaw('entreprise_id, achat_id, COUNT(DISTINCT reference) AS n')->get();
        foreach ($groupes as $g) {
            $id = (int) $g->entreprise_id;
            $parEntreprise[$id] = ($parEntreprise[$id] ?? 0) + (int) $g->n - 1;
        }
        ksort($parEntreprise);

        return $parEntreprise;
    }

    // ───────────────────────────── Les règles, sans base ─────────────────────

    /**
     * Range chaque numéro FNE dans une case, et une seule.
     *
     * @param  array<int, array<string, mixed>>  $pieces
     * @param  array<int, array<string, mixed>>  $achats  par identifiant
     * @return array<string, array<string, mixed>> par numéro FNE
     */
    public static function ranger(array $pieces, array $achats, string $nccEntreprise): array
    {
        $ncc = PortailFneFactureRecue::nccComparable($nccEntreprise);
        $numerosFne = $parNumero = [];
        foreach ($achats as $a) {
            if ($a['numero_fne'] !== '') {
                $numerosFne[$a['numero_fne']] = true;
            }
            if ($a['numero_fournisseur'] !== '') {
                $parNumero[$a['numero_fournisseur']][] = $a;
            }
        }

        // Un même numéro peut être relevé sous deux identifiants du portail :
        // une pièce, celle qui a trouvé son achat de préférence.
        $uniques = [];
        foreach ($pieces as $p) {
            $deja = $uniques[$p['reference']] ?? null;
            if ($deja === null || (! $deja['achat_id'] && $p['achat_id'])) {
                $uniques[$p['reference']] = $p;
            }
        }

        // Qui, parmi les pièces accrochées à un achat, est la sienne ?
        $groupes = [];
        foreach ($uniques as $reference => $p) {
            if ($p['achat_id'] && $p['subtype'] === 'normal') {
                $groupes[$p['achat_id']][] = $p;
            }
        }
        $titulaire = [];
        foreach ($groupes as $achatId => $groupe) {
            $achat = $achats[$achatId] ?? null;
            // L'achat porte le numéro d'une pièce du relevé : elle seule.
            if ($achat && isset($uniques[$achat['numero_fournisseur']])) {
                $titulaire[$achatId] = $achat['numero_fournisseur'];
                continue;
            }
            usort($groupe, fn ($x, $y) => [abs($x['ttc'] - ($achat['ttc'] ?? 0)) >= 1, $x['id']] <=> [abs($y['ttc'] - ($achat['ttc'] ?? 0)) >= 1, $y['id']]);
            $titulaire[$achatId] = $groupe[0]['reference'];
        }

        foreach ($uniques as $reference => &$p) {
            $sien = null;
            foreach ($parNumero[$reference] ?? [] as $a) {
                if ($a['facture']) {
                    $sien = $a;
                    break;
                }
            }
            $lie = $p['achat_id'] ? ($achats[$p['achat_id']] ?? null) : null;

            $p['case'] = match (true) {
                $sien !== null => self::ENTREE,
                ($ncc !== '' && PortailFneFactureRecue::nccComparable($p['emetteur_ncc']) === $ncc)
                    || isset($numerosFne[$reference])
                    || ! in_array($p['subtype'], ['normal', 'refund'], true) => self::AUTRE,
                $lie === null => match ($p['statut']) {
                    PortailFneFactureRecue::ECARTEE    => self::ECARTEE,
                    PortailFneFactureRecue::RAPPROCHEE => self::DISPARUE,
                    default                            => self::ATTENTE,
                },
                $p['subtype'] === 'refund' => $lie['facture'] && $lie['type'] === 'avoir' ? self::ENTREE : self::AVOIR,
                ($titulaire[$p['achat_id']] ?? null) !== $reference => self::AVALEE,
                ! $lie['facture'] || in_array($lie['type'], ['avoir', 'bapa'], true) => self::AILLEURS,
                default => self::ENTREE,
            };
            $p['achat'] = $sien ?? $lie;
            // Saisie à la main et rattachée malgré un autre montant : la bonne pièce ?
            $p['ecart'] = $p['case'] === self::ENTREE && $sien === null && $p['subtype'] === 'normal'
                ? round(($lie['ttc'] ?? 0) - $p['ttc'], 2) : 0.0;
        }
        unset($p);

        return $uniques;
    }

    /**
     * @param  array<string, array<string, mixed>>  $rangees
     * @param  array<int, array<string, mixed>>  $achats
     * @return array{certains: array<string, array<int, string>>, possibles: array<int, array<string, mixed>>, ressaisies: array<string, string>}
     */
    public static function doubles(array $rangees, array $achats): array
    {
        $certains = $avecPiece = [];
        foreach ($rangees as $p) {
            if ($p['case'] === self::ENTREE && $p['achat']) {
                $avecPiece[$p['achat']['id']] = true;
            }
        }
        $nomVersNcc = [];
        foreach ($achats as $a) {
            if ($a['facture'] && isset($rangees[$a['numero_fournisseur']])) {
                $certains[$a['numero_fournisseur']][] = $a['numero'];
                $avecPiece[$a['id']] = true;
            }
            $n = PortailFneFactureRecue::nccComparable($a['fournisseur_ncc']);
            if ($n !== '') {
                $nomVersNcc[self::nom($a['fournisseur_nom'])] = $n;
            }
        }

        $groupes = [];
        foreach ($achats as $a) {
            if (! $a['facture'] || $a['ttc'] < 1 || in_array($a['type'], ['avoir', 'bapa'], true)) {
                continue;
            }
            $nom = self::nom($a['fournisseur_nom']);
            $qui = PortailFneFactureRecue::nccComparable($a['fournisseur_ncc']) ?: ($nomVersNcc[$nom] ?? $nom);
            $groupes[$qui . '|' . round($a['ttc'])][] = $a;
        }

        $possibles = [];
        foreach ($groupes as $groupe) {
            // Un achat saisi à la main, sans pièce, en face d'un autre du même
            // montant. Deux pièces FNE distinctes ne sont pas un double.
            foreach ($groupe as $manuel) {
                if (isset($avecPiece[$manuel['id']])) {
                    continue;
                }
                $proche = null;
                foreach ($groupe as $autre) {
                    $fne = isset($avecPiece[$autre['id']]);
                    $jours = (int) round(abs(strtotime($manuel['date']) - strtotime($autre['date'])) / 86400);
                    if ($autre['id'] === $manuel['id'] || ($fne ? $jours > self::JOURS_DU_DOUTE : ($jours > 0 || $autre['id'] < $manuel['id']))) {
                        continue;
                    }
                    if ($proche === null || $jours < $proche['jours']) {
                        $proche = ['saisi' => $manuel['numero'], 'autre' => $autre['numero'], 'fne' => $fne, 'jours' => $jours, 'date' => $manuel['date'], 'ttc' => $manuel['ttc']];
                    }
                }
                if ($proche) {
                    $possibles[] = $proche;
                }
            }
        }

        // Une pièce manquante a pu être ressaisie à la main un autre jour : la
        // remettre à intégrer la compterait alors deux fois.
        $ressaisies = [];
        foreach ($rangees as $reference => $p) {
            $ncc = PortailFneFactureRecue::nccComparable($p['emetteur_ncc']);
            if ($p['subtype'] !== 'normal' || $ncc === '' || ! in_array($p['case'], self::MANQUANTES, true)) {
                continue;
            }
            foreach ($groupes[$ncc . '|' . round($p['ttc'])] ?? [] as $a) {
                if (! isset($avecPiece[$a['id']]) && abs(strtotime($a['date']) - strtotime($p['date'])) <= self::JOURS_DU_DOUTE * 86400) {
                    $ressaisies[$reference] = $a['numero'];
                    break;
                }
            }
        }

        return ['certains' => array_filter($certains, fn ($n) => count($n) > 1), 'possibles' => $possibles, 'ressaisies' => $ressaisies];
    }

    /**
     * Ce que la comptabilité porte de ces pièces et de ces achats.
     *
     * @param  array<string, array<string, mixed>>  $rangees
     * @param  array<int, array<string, mixed>>  $achats
     * @param  array<int, array<string, mixed>>  $operations  dans l'ordre de leur création
     * @return array<string, mixed>
     */
    public static function ecritures(array $rangees, array $achats, array $operations): array
    {
        $arrivees = $factures = $defaites = [];
        $decalees = ['nombre' => 0, 'ttc' => 0.0];
        $derniere = [];
        foreach ($operations as $o) {
            $ref = $o['reference'];
            switch ($o['type']) {
                case EcritureFactureRecueService::TYPE_OPERATION:
                    $arrivees[$ref] = ($arrivees[$ref] ?? 0) + 1;
                    $derniere[$ref] = $o;
                    break;
                case EcritureFactureRecueService::TYPE_ANNULATION:
                    $arrivees[$ref] = ($arrivees[$ref] ?? 0) - 1;
                    if (isset($derniere[$ref]) && substr($derniere[$ref]['date'], 0, 7) !== substr($o['date'], 0, 7)) {
                        $decalees['nombre']++;
                        $decalees['ttc'] += $derniere[$ref]['debit'];
                    }
                    break;
                case ComptabiliteService::TYPE_CONTRE_PASSATION_ACHAT:
                    $defaites[$ref][trim((string) strrchr($o['libelle'], ' '))] = true;
                    break;
                default:
                    $factures[$ref][] = $o;
            }
        }

        $r = ['decalees' => $decalees, 'sans' => [], 'deux_fois' => [], 'autre_montant' => [], 'arrivee_en_trop' => [], 'manquantes_hors_compta' => 0, 'attente_hors_compta' => 0];

        foreach ($achats as $a) {
            if (! $a['facture'] || $a['informatif'] || $a['ttc'] < 1) {
                continue;
            }
            $restent = array_values(array_filter($factures[$a['numero']] ?? [], fn ($o) => ! isset($defaites[$a['numero']][$o['saisie']])));
            if ($restent === []) {
                $r['sans'][] = $a['numero'];
            } elseif (count($restent) > 1) {
                $r['deux_fois'][] = $a['numero'];
            } elseif (max(abs($restent[0]['debit'] - $a['ttc']), abs($restent[0]['credit'] - $a['ttc'])) >= 1) {
                $r['autre_montant'][] = $a['numero'];
            }
        }

        foreach ($rangees as $ref => $p) {
            // Les avoirs reçus n'ont pas d'écriture d'arrivée.
            if ($p['subtype'] !== 'normal') {
                continue;
            }
            $portee = $arrivees[$ref] ?? 0;
            $attendue = $p['case'] === self::ATTENTE || ($p['case'] === self::ENTREE && ($p['achat']['informatif'] ?? false)) ? 1 : 0;
            if (in_array($p['case'], self::MANQUANTES, true)) {
                $r['manquantes_hors_compta'] += $portee <= 0 ? 1 : 0;
            } elseif ($portee > $attendue) {
                $r['arrivee_en_trop'][] = $ref;
            } elseif ($p['case'] === self::ATTENTE && $portee < 1) {
                $r['attente_hors_compta']++;
            }
        }

        return $r;
    }

    private static function nom(string $nom): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', mb_strtolower(\Illuminate\Support\Str::ascii($nom)));
    }

    // ───────────────────────────── La lecture ────────────────────────────────

    /** @return array<int, array<string, mixed>> par identifiant, toutes périodes confondues */
    private function achats(Entreprise $entreprise): array
    {
        $achats = [];
        // DB et non Eloquent : l'exercice affiché à l'écran filtre le modèle.
        DB::table('achats as a')->join('points_de_vente as p', 'p.id', '=', 'a.point_de_vente_id')
            ->leftJoin('fournisseurs as f', 'f.id', '=', 'a.fournisseur_id')
            ->where('p.entreprise_id', $entreprise->id)->orderBy('a.id')
            ->select('a.id', 'a.numero_facture', 'a.numero_facture_fournisseur', 'a.numero_fne', 'a.date_achat', 'a.montant_ttc',
                'a.etape', 'a.statut', 'a.type_facture', 'a.declaree_par_fournisseur', 'f.nom', 'f.ncc')
            ->get()->each(function ($a) use (&$achats) {
                $achats[(int) $a->id] = [
                    'id'                 => (int) $a->id,
                    'numero'             => (string) $a->numero_facture,
                    'numero_fournisseur' => trim((string) $a->numero_facture_fournisseur),
                    'numero_fne'         => trim((string) $a->numero_fne),
                    'date'               => substr((string) $a->date_achat, 0, 10),
                    'ttc'                => round((float) $a->montant_ttc, 2),
                    'type'               => (string) $a->type_facture,
                    // Une commande, une demande de prix ou une pièce annulée ne porte aucune charge.
                    'facture'            => ($a->etape === null || $a->etape === 'Facture') && ! str_starts_with((string) $a->statut, 'Annul'),
                    'informatif'         => (bool) $a->declaree_par_fournisseur && $a->type_facture !== 'bapa',
                    'fournisseur_nom'    => (string) $a->nom,
                    'fournisseur_ncc'    => (string) $a->ncc,
                ];
            });

        return $achats;
    }

    /** @return array<int, array<string, mixed>> */
    private function pieces(Entreprise $entreprise): array
    {
        $pieces = [];
        $sansTotal = [];
        PortailFneFactureRecue::recues()->where('entreprise_id', $entreprise->id)->orderBy('id')
            ->toBase()->select('id', 'reference', 'subtype', 'statut_rapprochement', 'achat_id', 'emetteur_ncc', 'date_facture', 'montant_ht', 'montant_ttc')
            ->get()->each(function ($p) use (&$pieces, &$sansTotal) {
                $pieces[(int) $p->id] = [
                    'id'           => (int) $p->id,
                    'reference'    => trim((string) $p->reference) ?: '#' . $p->id,
                    'subtype'      => (string) $p->subtype,
                    'statut'       => (string) $p->statut_rapprochement,
                    'achat_id'     => $p->achat_id ? (int) $p->achat_id : null,
                    'emetteur_ncc' => (string) $p->emetteur_ncc,
                    'date'         => substr((string) $p->date_facture, 0, 10),
                    'ttc'          => abs(round((float) $p->montant_ttc, 2)),
                ];
                if ((float) $p->montant_ttc === 0.0) {
                    $sansTotal[] = (int) $p->id;
                }
            });

        // Le relevé n'apporte pas toujours le total : il se refait sur les lignes.
        foreach (array_chunk($sansTotal, 200) as $ids) {
            foreach (PortailFneFactureRecue::with('lignes')->whereIn('id', $ids)
                ->get(['id', 'montant_ht', 'montant_tva', 'montant_ttc', 'autres_taxes']) as $p) {
                $pieces[$p->id]['ttc'] = abs($p->totaux()['ttc']);
            }
        }

        return array_values($pieces);
    }

    /** @return array<int, array<string, mixed>> */
    private function operations(Entreprise $entreprise): array
    {
        return DB::table('operations as o')->leftJoin('ecritures_comptables as e', 'e.operation_id', '=', 'o.id')
            ->where('o.entreprise_id', $entreprise->id)
            ->whereIn('o.type_operation', ['FactureAchat', 'AvoirAchat', ComptabiliteService::TYPE_CONTRE_PASSATION_ACHAT,
                EcritureFactureRecueService::TYPE_OPERATION, EcritureFactureRecueService::TYPE_ANNULATION])
            ->groupBy('o.id', 'o.type_operation', 'o.reference_document', 'o.date_operation', 'o.numero_saisie', 'o.libelle_general')
            ->orderBy('o.id')
            ->selectRaw('o.id, o.type_operation, o.reference_document, o.date_operation, o.numero_saisie, o.libelle_general, COALESCE(SUM(e.debit), 0) AS debit, COALESCE(SUM(e.credit), 0) AS credit')
            ->get()->map(fn ($o) => [
                'type'      => (string) $o->type_operation,
                'reference' => (string) $o->reference_document,
                'date'      => substr((string) $o->date_operation, 0, 10),
                'saisie'    => (string) $o->numero_saisie,
                'libelle'   => (string) $o->libelle_general,
                'debit'     => round((float) $o->debit, 2),
                'credit'    => round((float) $o->credit, 2),
            ])->all();
    }
}
