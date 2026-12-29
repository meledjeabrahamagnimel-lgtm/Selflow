<?php

namespace App\Modules\Admin\Services;

use App\Modules\Admin\Modeles\Vente;
use App\Modules\Admin\Modeles\VenteDetail;
use App\Support\Structure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Qui a fait quel acte (29/12/2026, laboratoire).
 *
 * Une ligne de vente porte un patient (`vente_details.patient_id`) ou
 * plusieurs (`vente_detail_patients`). Ce service est le seul à lire et à
 * écrire ce lien. Il ne touche qu'à lui : ni quantité, ni montant, ni numéro,
 * ni certification, ni rien de ce qui part à la DGI.
 */
class PatientsDesVentesService
{
    /** Rien à ranger : la facture n'a pas de patient enregistré. */
    public const SANS_PATIENT = 'sans_patient';

    /** Chaque acte a son patient, chaque patient a son acte. */
    public const COMPLETE = 'complete';

    /** Ce qui manque se déduit sans doute possible. */
    public const DEDUCTIBLE = 'deductible';

    /** Plusieurs patients, et rien ne dit qui a fait quoi : à choisir à la main. */
    public const A_CHOISIR = 'a_choisir';

    /** Le patient de la facture et ceux de sa liste ne sont plus les mêmes. */
    public const A_VERIFIER = 'a_verifier';

    public static function pret(): bool
    {
        return Structure::aTable('vente_patients') && Structure::aColonne('vente_details', 'patient_id');
    }

    /**
     * Les lignes d'une pièce et leurs patients, dans l'ordre des lignes.
     *
     * @return Collection<int, array{detail: VenteDetail, patients: array<int, int>}>
     */
    public static function lignes(int $venteId): Collection
    {
        if (! self::pret()) {
            return collect();
        }
        $details = VenteDetail::with('produit:id,nom')->where('vente_id', $venteId)->orderBy('id')->get();
        $partages = Structure::aTable('vente_detail_patients') && $details->isNotEmpty()
            ? DB::table('vente_detail_patients')->whereIn('vente_detail_id', $details->pluck('id')->all())
                ->orderBy('id')->get(['vente_detail_id', 'client_id'])->groupBy('vente_detail_id')
            : collect();

        return $details->map(fn (VenteDetail $d) => [
            'detail' => $d,
            'patients' => $partages->has($d->id)
                ? $partages[$d->id]->pluck('client_id')->map(fn ($id) => (int) $id)->values()->all()
                : ($d->patient_id ? [(int) $d->patient_id] : []),
        ]);
    }

    public static function nomDeLActe(VenteDetail $detail): string
    {
        return trim((string) ($detail->libelle_virtuel ?: ($detail->produit->nom ?? ''))) ?: 'Acte';
    }

    /** @return array<int, int> les patients de la facture, dans l'ordre de saisie */
    public static function patients(int $venteId): array
    {
        return Structure::aTable('vente_patients')
            ? DB::table('vente_patients')->where('vente_id', $venteId)->orderBy('id')->pluck('client_id')->map(fn ($id) => (int) $id)->all()
            : [];
    }

    /**
     * Les patients d'une ligne : un seul reste sur la ligne, plusieurs vont
     * dans la table des lignes partagées. Une liste vide détache la ligne.
     *
     * Tant que la migration du 29/12/2026 n'est pas jouée, plusieurs patients
     * ne peuvent pas s'écrire : la ligne garde le premier, comme avant.
     */
    public static function affecter(int $detailId, array $patients): void
    {
        if (! Structure::aColonne('vente_details', 'patient_id')) {
            return;
        }
        $patients = array_values(array_unique(array_filter(array_map('intval', $patients))));
        $partage = Structure::aTable('vente_detail_patients');
        $seul = count($patients) === 1 || ! $partage ? ($patients[0] ?? null) : null;

        // Par la table et non par le modèle : la ligne n'a pas changé, sa date
        // de modification et les observateurs n'ont pas à le croire.
        DB::table('vente_details')->where('id', $detailId)->update(['patient_id' => $seul]);
        if (! $partage) {
            return;
        }
        DB::table('vente_detail_patients')->where('vente_detail_id', $detailId)->delete();
        if (count($patients) > 1) {
            DB::table('vente_detail_patients')->insert(array_map(fn ($id) => [
                'vente_detail_id' => $detailId, 'client_id' => $id, 'created_at' => now(), 'updated_at' => now(),
            ], $patients));
        }
    }

    /** La liste des patients de la facture devient exactement celle-ci. */
    public static function poserLesPatients(int $venteId, array $patients): void
    {
        if (! Structure::aTable('vente_patients')) {
            return;
        }
        $patients = array_values(array_unique(array_filter(array_map('intval', $patients))));
        DB::table('vente_patients')->where('vente_id', $venteId)->whereNotIn('client_id', $patients)->delete();
        DB::table('vente_patients')->insertOrIgnore(array_map(fn ($id) => [
            'vente_id' => $venteId, 'client_id' => $id, 'created_at' => now(), 'updated_at' => now(),
        ], $patients));
    }

    /**
     * Où en est la facture, et ce qui se déduit sans doute possible.
     *
     * Deux cas seulement se déduisent :
     *  - un seul patient : tous les actes sont les siens ;
     *  - un seul acte, en quantité au moins égale au nombre de patients : ils
     *    sont sur la facture pour cet acte, puisqu'elle n'en porte pas d'autre.
     * Tout le reste se choisit à la main : un acte de laboratoire ne se devine pas.
     *
     * @return array{etat: string, patients: array<int, int>, lignes: array<int, array<int, int>>}
     *         `lignes` : ligne => patients à écrire (vide si rien à écrire)
     */
    public static function examiner(Vente $vente): array
    {
        $lignes = self::lignes((int) $vente->id);
        $patients = self::patients((int) $vente->id);
        $rendu = fn (string $etat, array $aEcrire = []) => ['etat' => $etat, 'patients' => $patients, 'lignes' => $aEcrire];

        // Celui que la pièce désigne elle-même : le bénéficiaire quand un
        // prestataire paie, le client sinon.
        $designe = (int) ($vente->apporteur_id ? $vente->beneficiaire_id : $vente->client_id);

        // Une facture de prestataire dont le bénéficiaire n'a jamais été porté
        // dans la liste : c'est son patient (reprise du 24/11/2026).
        if ($patients === [] && $vente->apporteur_id && $designe) {
            $patients = [$designe];
        }
        if ($patients === [] || $lignes->isEmpty()) {
            return $rendu(self::SANS_PATIENT);
        }

        $rattaches = $lignes->pluck('patients')->flatten()->unique();
        // La pièce a été modifiée depuis (patient changé) : on ne tranche pas.
        if (($designe && ! in_array($designe, $patients, true)) || $rattaches->diff($patients)->isNotEmpty()) {
            return $rendu(self::A_VERIFIER);
        }

        $sansPatient = $lignes->filter(fn ($l) => $l['patients'] === []);
        $sansActe = array_diff($patients, $rattaches->all());
        if ($sansPatient->isEmpty() && $sansActe === []) {
            return $rendu(self::COMPLETE);
        }

        if (count($patients) === 1) {
            return $rendu(self::DEDUCTIBLE, $sansPatient->mapWithKeys(fn ($l) => [(int) $l['detail']->id => $patients])->all());
        }
        if ($lignes->count() === 1 && (float) $lignes->first()['detail']->quantite >= count($patients)
            && Structure::aTable('vente_detail_patients')) {
            return $rendu(self::DEDUCTIBLE, [(int) $lignes->first()['detail']->id => $patients]);
        }

        return $rendu(self::A_CHOISIR);
    }

    /**
     * Les factures d'une entreprise où il manque un patient à un acte, ou un
     * acte à un patient. Toutes les périodes : une ancienne facture se complète
     * comme une récente. Les avoirs suivent leur facture, ils n'y sont pas.
     */
    public static function requeteACompleter(int $entrepriseId): Builder
    {
        $partage = Structure::aTable('vente_detail_patients');

        return Vente::withoutGlobalScopes()
            ->whereIn('point_de_vente_id', DB::table('points_de_vente')->where('entreprise_id', $entrepriseId)->select('id'))
            ->where('etape', 'Facture')
            ->where(fn ($q) => $q->whereNull('type_facture')->orWhere('type_facture', '!=', 'avoir'))
            ->where(fn ($q) => $q->whereNull('statut')->orWhere('statut', '!=', Vente::STATUT_ANNULEE))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('vente_patients as vp')->whereColumn('vp.vente_id', 'ventes.id'))
            ->where(fn ($q) => $q
                // un acte sans patient
                ->whereExists(fn ($d) => $d->selectRaw('1')->from('vente_details as d')->whereColumn('d.vente_id', 'ventes.id')->whereNull('d.patient_id')
                    ->when($partage, fn ($d) => $d->whereNotExists(fn ($p) => $p->selectRaw('1')->from('vente_detail_patients as dp')->whereColumn('dp.vente_detail_id', 'd.id'))))
                // un patient sans acte
                ->orWhereExists(fn ($v) => $v->selectRaw('1')->from('vente_patients as v2')->whereColumn('v2.vente_id', 'ventes.id')
                    ->whereNotExists(fn ($d) => $d->selectRaw('1')->from('vente_details as d2')->whereColumn('d2.vente_id', 'ventes.id')->whereColumn('d2.patient_id', 'v2.client_id'))
                    ->when($partage, fn ($v) => $v->whereNotExists(fn ($d) => $d->selectRaw('1')->from('vente_details as d3')
                        ->join('vente_detail_patients as dp3', 'dp3.vente_detail_id', '=', 'd3.id')
                        ->whereColumn('d3.vente_id', 'ventes.id')->whereColumn('dp3.client_id', 'v2.client_id')))));
    }

    /** Écrit ce que `examiner()` a déduit. Rend vrai si quelque chose a été écrit. */
    public static function ecrireLeDeduit(Vente $vente): bool
    {
        $examen = self::examiner($vente);
        if ($examen['etat'] !== self::DEDUCTIBLE) {
            return false;
        }
        DB::transaction(function () use ($vente, $examen) {
            self::poserLesPatients((int) $vente->id, $examen['patients']);
            foreach ($examen['lignes'] as $detailId => $patients) {
                self::affecter($detailId, $patients);
            }
        });

        return true;
    }

    /**
     * Une pièce née d'une autre (devis → commande → facture, reçu → facture)
     * emporte ses patients. Les lignes se retrouvent par leur correspondance
     * ancienne ligne => nouvelle ligne.
     *
     * @param array<int, int> $correspondance
     */
    public static function copier(int $deLaVente, int $versLaVente, array $correspondance): void
    {
        $patients = self::patients($deLaVente);
        if ($patients !== []) {
            self::poserLesPatients($versLaVente, $patients);
        }
        foreach (self::lignes($deLaVente) as $l) {
            $nouvelle = $correspondance[(int) $l['detail']->id] ?? null;
            if ($nouvelle && $l['patients'] !== []) {
                self::affecter((int) $nouvelle, $l['patients']);
            }
        }
    }

    /** Avant d'effacer les lignes d'une pièce : leurs partages partent avec elles. */
    public static function oublierLesLignes(int $venteId): void
    {
        if (Structure::aTable('vente_detail_patients')) {
            DB::table('vente_detail_patients')->whereIn('vente_detail_id',
                DB::table('vente_details')->where('vente_id', $venteId)->select('id'))->delete();
        }
    }
}
