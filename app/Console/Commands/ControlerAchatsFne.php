<?php

namespace App\Console\Commands;

use App\Modules\Admin\Modeles\Entreprise;
use App\Modules\Admin\Services\ControleAchatsFneService as Controle;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Les achats relevés au portail FNE sont-ils tous dans Selflow, une seule
 * fois, et en comptabilité ? (29/12/2026, L'ARTISAN AUTOMOBILE)
 *
 * LECTURE SEULE. La sortie est faite pour être recopiée dans une conversation :
 * des nombres, des numéros de pièce, des dates et des montants, jamais un nom
 * de fournisseur.
 *
 *   php artisan portail-fne:controler-achats ARTISAN
 *   php artisan portail-fne:controler-achats 96 --tout
 */
class ControlerAchatsFne extends Command
{
    protected $signature = 'portail-fne:controler-achats
                            {entreprise* : identifiant, ou un ou plusieurs morceaux de son nom ; chaque dossier trouvé est contrôlé}
                            {--tout : toutes les pièces, et non les 30 premières de chaque liste}';

    protected $description = 'Compare les achats relevés au portail FNE avec ceux entrés dans Selflow et leurs écritures (lecture seule).';

    private const MOTIFS = [
        Controle::AVALEE   => 'accrochées à l\'achat d\'une autre facture',
        Controle::DISPARUE => 'marquées rapprochées, sans achat',
        Controle::AILLEURS => 'accrochées à une commande, un avoir ou une pièce annulée',
        Controle::AVOIR    => 'avoirs accrochés à une facture, sans être entrés comme avoirs',
    ];

    public function handle(Controle $controle): int
    {
        $entreprises = $this->trouver((array) $this->argument('entreprise'));
        if ($entreprises->isEmpty()) {
            $this->error('Aucune entreprise à ce nom ou à ce numéro.');

            return self::FAILURE;
        }

        $this->line('Lecture seule : rien n\'est modifié.');
        foreach ($entreprises as $entreprise) {
            $this->uneEntreprise($entreprise, $controle);
        }

        $ailleurs = array_diff_key($controle->memeSigneAilleurs(), array_flip($entreprises->pluck('id')->all()));
        $this->newLine();
        $this->line('Autres entreprises où des factures partagent un même achat : ' . ($ailleurs === [] ? 'aucune.'
            : collect($ailleurs)->map(fn ($n, $id) => "n° {$id} ({$n})")->implode(', ') . '.'));

        return self::SUCCESS;
    }

    private function uneEntreprise(Entreprise $entreprise, Controle $controle): void
    {
        $r = $controle->controler($entreprise);
        $pieces = collect($r['pieces']);
        $sites = DB::table('points_de_vente')->where('entreprise_id', $entreprise->id)->count();

        $this->newLine();
        $this->info("{$entreprise->nom} (n° {$entreprise->id}, {$sites} point(s) de vente)");
        if ($pieces->isEmpty()) {
            $this->line("  Aucune facture d'achat relevée au portail ; {$r['achats']} achat(s) dans Selflow.");

            return;
        }

        $manquantes = $pieces->whereIn('case', Controle::MANQUANTES)->sortBy('date');
        $this->line('  Relevé du portail, du ' . $this->jour($r['du']) . ' au ' . $this->jour($r['au']));
        $this->ligne('Pièces reçues', $pieces, 2);
        $this->ligne('Entrées dans Selflow', $pieces->where('case', Controle::ENTREE));
        $this->ligne('Encore à intégrer', $pieces->where('case', Controle::ATTENTE));
        $this->ligne('Écartées par un utilisateur', $pieces->where('case', Controle::ECARTEE));
        $this->ligne('Bordereaux, proformas', $pieces->where('case', Controle::AUTRE));
        $this->ligne('MANQUANTES', $manquantes);
        foreach (self::MOTIFS as $case => $motif) {
            $n = $manquantes->where('case', $case)->count();
            if ($n > 0) {
                $this->line("        dont {$n} {$motif}");
            }
        }
        if ($r['relevees_deux_fois'] > 0) {
            $this->line("  ({$r['relevees_deux_fois']} numéro(s) relevé(s) deux fois, compté(s) une seule)");
        }

        $certains = $r['doubles']['certains'];
        $possibles = $r['doubles']['possibles'];
        $this->newLine();
        $this->line('  Doubles certains (même numéro FNE sur plusieurs achats) : ' . count($certains));
        $this->line('  Doubles possibles (saisi à la main, même fournisseur et même TTC) : ' . count($possibles));

        $e = $r['ecritures'];
        $this->newLine();
        $this->line('  Comptabilité');
        $this->line('    Manquantes absentes aussi des écritures : ' . $e['manquantes_hors_compta']);
        $this->line('    À intégrer, sans écriture d\'arrivée : ' . $e['attente_hors_compta']);
        $this->line('    Écriture d\'arrivée en trop : ' . count($e['arrivee_en_trop']));
        $this->line('    Achats sans écriture : ' . count($e['sans']));
        $this->line('    Achats écrits deux fois : ' . count($e['deux_fois']));
        $this->line('    Achats dont l\'écriture n\'a pas le montant : ' . count($e['autre_montant']));
        $this->line("    À part, effet de date (annulation un autre mois que la facture) : {$e['decalees']['nombre']}, " . $this->francs($e['decalees']['ttc']));

        $ecarts = $pieces->filter(fn ($p) => abs($p['ecart']) >= 1);

        $this->lister('Manquantes', $manquantes->map(fn ($p) => $this->jour($p['date']) . '  ' . $p['reference'] . '  ' . $this->francs($p['ttc'])
            . ($p['achat'] ? "  sur {$p['achat']['numero']}" : '')
            . (isset($r['doubles']['ressaisies'][$p['reference']]) ? "  (déjà saisie à la main ? {$r['doubles']['ressaisies'][$p['reference']]})" : '')));
        $this->lister('Doubles certains', collect($certains)->map(fn ($n, $ref) => "{$ref} : " . implode(', ', $n)));
        $this->lister('Doubles possibles', collect($possibles)->map(fn ($d) => $this->jour($d['date']) . "  {$d['saisi']} et {$d['autre']}  " . $this->francs($d['ttc']) . ($d['jours'] ? "  à {$d['jours']} jour(s)" : '  même jour')));
        $this->lister('Saisies à la main, rattachées malgré un autre montant', $ecarts->map(fn ($p) => "{$p['reference']} et {$p['achat']['numero']}  écart " . $this->francs($p['ecart'])));
        $this->lister('Écriture d\'arrivée en trop', collect($e['arrivee_en_trop']));
        $this->lister('Achats sans écriture', collect($e['sans']));
        $this->lister('Achats écrits deux fois', collect($e['deux_fois']));
        $this->lister('Achats dont l\'écriture n\'a pas le montant', collect($e['autre_montant']));
    }

    private function ligne(string $titre, $pieces, int $retrait = 4): void
    {
        $factures = $pieces->where('subtype', '!=', 'refund');
        $avoirs = $pieces->where('subtype', 'refund');
        $this->line(str_repeat(' ', $retrait) . $titre . ' : ' . $factures->count() . ' facture(s), ' . $this->francs($factures->sum('ttc'))
            . ($avoirs->isNotEmpty() ? ' ; ' . $avoirs->count() . ' avoir(s), ' . $this->francs($avoirs->sum('ttc')) : ''));
    }

    private function lister(string $titre, $lignes): void
    {
        if ($lignes->isEmpty()) {
            return;
        }
        $montrees = $this->option('tout') ? $lignes : $lignes->take(30);
        $this->newLine();
        $this->line("  {$titre}");
        foreach ($montrees as $l) {
            $this->line("    {$l}");
        }
        if ($lignes->count() > $montrees->count()) {
            $this->line('    … et ' . ($lignes->count() - $montrees->count()) . ' autres (--tout pour les voir)');
        }
    }

    private function francs(float $montant): string
    {
        return number_format($montant, 0, ',', ' ') . ' F';
    }

    private function jour(?string $date): string
    {
        return $date ? date('d/m/Y', strtotime($date)) : '?';
    }

    /** Un nom peut désigner plusieurs dossiers : tous sont contrôlés. */
    private function trouver(array $saisies)
    {
        $saisies = array_values(array_filter(array_map('trim', $saisies), fn ($s) => $s !== ''));

        return Entreprise::query()->where(function ($q) use ($saisies) {
            foreach ($saisies as $s) {
                ctype_digit($s) ? $q->orWhere('id', (int) $s) : $q->orWhereRaw('LOWER(nom) like ?', ['%' . mb_strtolower($s) . '%']);
            }
            if ($saisies === []) {
                $q->whereRaw('1 = 0');
            }
        })->orderBy('id')->limit(20)->get();
    }
}
