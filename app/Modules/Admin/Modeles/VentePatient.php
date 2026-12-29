<?php

namespace App\Modules\Admin\Modeles;

use App\Modules\Admin\Services\PatientsDesVentesService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un patient d'une facture (24/11/2026, laboratoire) : la facture est payée par
 * le prestataire externe (ou par le patient venu seul) ; ses patients sont ici.
 * Lu sans toucher au modèle `Vente` (périmètre FNE).
 *
 * Qui a fait quel acte se lit et s'écrit dans `PatientsDesVentesService`.
 */
class VentePatient extends Model
{
    protected $table = 'vente_patients';

    protected $fillable = ['vente_id', 'client_id'];

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'client_id');
    }

    /**
     * Les patients d'une facture, avec le nombre de leurs actes et leur
     * sous-total. Une ligne partagée se répartit à parts égales, et seulement
     * si sa quantité est celle de ses patients (un acte chacun) : sinon rien
     * ne dit la part de chacun, et `total` vaut `null` plutôt qu'un faux montant.
     */
    public static function detailPour(int $venteId): array
    {
        if (! \App\Support\Structure::aTable('vente_patients')) {
            return [];
        }
        $patients = self::with('patient:id,nom,telephone')->where('vente_id', $venteId)->orderBy('id')->get();
        if ($patients->isEmpty()) {
            return [];
        }

        $actes = [];
        $totaux = [];
        foreach (PatientsDesVentesService::lignes($venteId) as $l) {
            $nombre = count($l['patients']);
            foreach ($l['patients'] as $id) {
                $actes[$id] = ($actes[$id] ?? 0) + 1;
                $part = match (true) {
                    $nombre === 1 => (float) $l['detail']->montant_ttc,
                    (float) $l['detail']->quantite === (float) $nombre => (float) $l['detail']->montant_ttc / $nombre,
                    default => null,
                };
                $totaux[$id] = $part === null || (array_key_exists($id, $totaux) && $totaux[$id] === null)
                    ? null : ($totaux[$id] ?? 0.0) + $part;
            }
        }

        return $patients->map(fn ($p) => [
            'id' => $p->client_id,
            'nom' => $p->patient?->nom ?? 'Patient',
            'tel' => $p->patient?->telephone,
            'lignes' => $actes[$p->client_id] ?? 0,
            'total' => array_key_exists($p->client_id, $totaux) ? $totaux[$p->client_id] : 0.0,
        ])->values()->all();
    }

    /**
     * Les patients rangés sous l'acte qu'ils ont fait (14/12/2026, CPPA) :
     * l'apporteur voit, acte par acte, qui l'a fait. Un patient qui a fait
     * deux actes figure sous les deux. L'ordre est celui des lignes. Deux
     * patients du même nom restent deux patients.
     *
     * @return array<int, array{acte: string, patients: array<int, string>, nombre: int, total: float}>
     */
    public static function parActe(int $venteId): array
    {
        $lignes = PatientsDesVentesService::lignes($venteId)->filter(fn ($l) => $l['patients'] !== []);
        if ($lignes->isEmpty()) {
            return [];
        }
        $noms = Client::whereIn('id', $lignes->pluck('patients')->flatten()->unique()->all())->pluck('nom', 'id');

        $actes = [];
        foreach ($lignes as $l) {
            $acte = PatientsDesVentesService::nomDeLActe($l['detail']);
            $cle = mb_strtolower($acte);
            $actes[$cle] ??= ['acte' => $acte, 'patients' => [], 'nombre' => 0, 'total' => 0.0];
            foreach ($l['patients'] as $id) {
                $actes[$cle]['patients'][$id] = (string) ($noms[$id] ?? 'Patient');
            }
            $actes[$cle]['nombre'] += (int) max(1, round((float) $l['detail']->quantite));
            $actes[$cle]['total'] += (float) $l['detail']->montant_ttc;
        }

        return array_values(array_map(fn ($a) => ['patients' => array_values($a['patients'])] + $a, $actes));
    }

    /**
     * Les patients de la facture qu'aucun acte ne porte, quand d'autres sont
     * rangés : sans eux, un nom disparaissait du document sans un mot.
     *
     * @return array<int, string>
     */
    public static function sansActe(int $venteId): array
    {
        $rattaches = PatientsDesVentesService::lignes($venteId)->pluck('patients')->flatten()->unique();
        if ($rattaches->isEmpty() || ! \App\Support\Structure::aTable('vente_patients')) {
            return [];
        }

        return self::with('patient:id,nom')->where('vente_id', $venteId)->whereNotIn('client_id', $rattaches->all())
            ->orderBy('id')->get()->map(fn ($p) => (string) ($p->patient?->nom ?? 'Patient'))->values()->all();
    }
}
