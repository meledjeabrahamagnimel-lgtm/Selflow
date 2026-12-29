<?php

namespace App\Console\Commands;

use App\Modules\Admin\Modeles\Entreprise;
use App\Modules\Admin\Modeles\Vente;
use App\Modules\Admin\Services\PatientsDesVentesService;
use App\Support\Structure;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Les patients des anciennes factures d'un laboratoire, rangés sous leur acte
 * (29/12/2026).
 *
 * Sans `--appliquer` : un constat et un aperçu, rien n'est écrit. Avec : ce qui
 * se déduit sans doute possible est rattaché (voir
 * `PatientsDesVentesService::examiner`), le reste est listé et se choisit dans
 * l'application, sur la page « Factures à compléter ».
 *
 * Seul le lien entre une ligne et ses patients s'écrit. Ni montant, ni ligne,
 * ni numéro, ni certification.
 *
 * La sortie est faite pour être recopiée dans une conversation : des nombres et
 * des numéros de facture, jamais un nom de patient ni un acte.
 *
 *   php artisan selflow:patients-des-factures CPPA patholog
 *   php artisan selflow:patients-des-factures 12 --appliquer
 */
class PatientsDesFactures extends Command
{
    protected $signature = 'selflow:patients-des-factures
                            {entreprise* : identifiant, ou un ou plusieurs morceaux de son nom}
                            {--appliquer : rattacher ce qui se déduit (sans cette option : aperçu, rien n\'est écrit)}
                            {--tout : tous les numéros de facture, et non les 30 premiers}';

    protected $description = 'Factures d\'un laboratoire dont les actes n\'ont pas leurs patients : constat, puis rattachement de ce qui est certain (--appliquer).';

    private const TITRES = [
        PatientsDesVentesService::COMPLETE     => 'Complètes : chaque acte a ses patients',
        PatientsDesVentesService::DEDUCTIBLE   => 'Rattachables sans doute possible',
        PatientsDesVentesService::A_CHOISIR    => 'À compléter à la main (plusieurs patients)',
        PatientsDesVentesService::A_VERIFIER   => 'À vérifier (le patient de la facture a changé)',
        PatientsDesVentesService::SANS_PATIENT => 'Sans patient enregistré',
    ];

    public function handle(): int
    {
        $entreprise = $this->trouver((array) $this->argument('entreprise'));
        if (! $entreprise) {
            return self::FAILURE;
        }
        if (! PatientsDesVentesService::pret()) {
            $this->error('La structure des patients manque : lancez d\'abord php artisan migrate --force.');

            return self::FAILURE;
        }
        if ($this->option('appliquer') && ! Structure::aTable('vente_detail_patients')) {
            $this->error('La table des actes partagés manque : lancez d\'abord php artisan migrate --force.');

            return self::FAILURE;
        }

        $appliquer = (bool) $this->option('appliquer');
        $this->info("Entreprise #{$entreprise->id} {$entreprise->nom}");
        $this->line('Option « Prestataires externes et patients » : ' . ($entreprise->aAttribution('apporteurs') ? 'active' : 'NON ACTIVE'));
        $this->line($appliquer ? 'Mode ÉCRITURE : les patients certains sont rattachés.' : 'Mode APERÇU : rien n\'est écrit.');
        $this->newLine();

        $numeros = array_fill_keys(array_keys(self::TITRES), []);
        $normalisees = array_fill_keys(array_keys(self::TITRES), 0);
        // Celles qui n'ont aucun patient, par origine : c'est là que se voit
        // une saisie faite sans patient, ou une facture venue du portail.
        $origines = ['avec un prestataire' => 0, 'venues du portail FNE' => 0, 'autres' => 0];
        $actes = ['total' => 0, 'avec' => 0, 'plus' => []];
        $ecrites = 0;

        // Toutes les périodes, sans l'exercice de l'écran.
        Vente::withoutGlobalScopes()
            ->whereIn('point_de_vente_id', DB::table('points_de_vente')->where('entreprise_id', $entreprise->id)->select('id'))
            ->where('etape', 'Facture')
            ->where(fn ($q) => $q->whereNull('type_facture')->orWhere('type_facture', '!=', 'avoir'))
            ->where(fn ($q) => $q->whereNull('statut')->orWhere('statut', '!=', Vente::STATUT_ANNULEE))
            ->orderBy('id')
            ->chunkById(200, function ($ventes) use (&$numeros, &$normalisees, &$origines, &$actes, &$ecrites, $appliquer) {
                foreach ($ventes as $vente) {
                    $examen = PatientsDesVentesService::examiner($vente);
                    $etat = $examen['etat'];
                    $numeros[$etat][] = $vente->numero_facture;
                    $normalisees[$etat] += $vente->normalise ? 1 : 0;

                    if ($etat === PatientsDesVentesService::SANS_PATIENT) {
                        $origines[str_contains((string) $vente->autres_mentions, 'portail FNE de la DGI') ? 'venues du portail FNE' : ($vente->apporteur_id ? 'avec un prestataire' : 'autres')]++;
                        continue;
                    }
                    foreach (PatientsDesVentesService::lignes((int) $vente->id) as $l) {
                        $actes['total']++;
                        $actes['avec'] += $l['patients'] !== [] ? 1 : 0;
                        if (count($examen['patients']) > 1 && $etat === PatientsDesVentesService::COMPLETE && (float) $l['detail']->quantite > count($l['patients'])) {
                            $actes['plus'][$vente->numero_facture] = true;
                        }
                    }
                    if ($appliquer && PatientsDesVentesService::ecrireLeDeduit($vente)) {
                        $ecrites++;
                    }
                }
            });

        $this->table(['Factures', 'Nombre', 'dont normalisées'], collect(self::TITRES)
            ->map(fn ($titre, $etat) => [$titre, count($numeros[$etat]), $normalisees[$etat]])->values()->all());
        $this->line("Actes des factures qui ont des patients : {$actes['total']}, dont {$actes['avec']} avec leur patient" . ($appliquer ? ' avant cette commande' : '') . '.');
        if ($numeros[PatientsDesVentesService::SANS_PATIENT] !== []) {
            $this->line('Sans patient enregistré : ' . collect($origines)->map(fn ($n, $quoi) => "{$n} {$quoi}")->implode(', ') . '.');
        }
        $this->newLine();

        $this->lister('À compléter à la main', $numeros[PatientsDesVentesService::A_CHOISIR]);
        $this->lister('À vérifier', $numeros[PatientsDesVentesService::A_VERIFIER]);
        $this->lister('Complètes, mais avec une quantité plus grande que le nombre de patients cochés (à regarder si un patient manque)', array_keys($actes['plus']));

        if ($appliquer) {
            $this->info("{$ecrites} facture(s) rattachée(s). Aucun montant, aucun numéro, rien de la DGI n'a changé.");
        } elseif ($numeros[PatientsDesVentesService::DEDUCTIBLE] !== []) {
            $this->line('Pour écrire : la même commande avec --appliquer.');
        }
        if ($numeros[PatientsDesVentesService::A_CHOISIR] !== [] || $numeros[PatientsDesVentesService::A_VERIFIER] !== []) {
            $this->line('Le reste se complète dans l\'application : Prestataires externes, puis « Les compléter ».');
        }

        return self::SUCCESS;
    }

    private function lister(string $titre, array $numeros): void
    {
        if ($numeros === []) {
            return;
        }
        $montres = $this->option('tout') ? $numeros : array_slice($numeros, 0, 30);
        $reste = count($numeros) - count($montres);
        $this->line($titre . ' (' . count($numeros) . ') : ' . implode(', ', $montres) . ($reste > 0 ? " … et {$reste} autres (--tout pour les voir)" : ''));
        $this->newLine();
    }

    /** Une seule entreprise, ou rien : on liste, on ne devine pas. */
    private function trouver(array $saisies): ?Entreprise
    {
        $saisies = array_values(array_filter(array_map('trim', $saisies), fn ($s) => $s !== ''));
        if (count($saisies) === 1 && ctype_digit($saisies[0])) {
            $entreprise = Entreprise::find((int) $saisies[0]);
            if (! $entreprise) {
                $this->error("Aucune entreprise #{$saisies[0]}.");
            }

            return $entreprise;
        }

        $trouvees = Entreprise::query()->where(function ($q) use ($saisies) {
            foreach ($saisies as $s) {
                $q->orWhereRaw('LOWER(nom) like ?', ['%' . mb_strtolower($s) . '%']);
            }
        })->orderBy('id')->limit(20)->get();
        if ($trouvees->count() === 1) {
            return $trouvees->first();
        }
        $this->error($trouvees->isEmpty() ? 'Aucune entreprise à ce nom.' : 'Plusieurs entreprises possibles : relancez avec l\'identifiant.');
        if ($trouvees->isNotEmpty()) {
            $this->table(['Id', 'Entreprise'], $trouvees->map(fn ($e) => [$e->id, $e->nom])->all());
        }

        return null;
    }
}
