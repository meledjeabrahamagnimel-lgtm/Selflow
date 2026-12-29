<?php

namespace App\Modules\Admin\Controleurs;

use App\Http\Controllers\Controller;
use App\Modules\Admin\Modeles\Client;
use App\Modules\Admin\Modeles\Vente;
use App\Modules\Admin\Services\PatientsDesVentesService;
use App\Modules\Admin\Traits\JournaliseActions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Dire après coup qui a fait quel acte (29/12/2026, laboratoire).
 *
 * Une facture normalisée ne se modifie plus, mais ranger ses patients sous
 * leurs actes ne change rien de ce qui est certifié : ni ligne, ni quantité, ni
 * montant, ni payeur. Cet écran n'écrit que ce rangement.
 */
class PatientsDeVenteControleur extends Controller
{
    use JournaliseActions;

    private function entreprise()
    {
        $entreprise = Auth::user()->entreprise;
        abort_unless($entreprise?->aAttribution('apporteurs') && PatientsDesVentesService::pret(), 404);

        return $entreprise;
    }

    /** La facture par son adresse, quelle que soit la période affichée : les anciennes sont le but. */
    private function facture(string $uuid): Vente
    {
        $vente = Vente::withoutGlobalScopes()->with(['client:id,nom', 'pointDeVente:id,nom,entreprise_id'])->where('uuid', $uuid)->firstOrFail();
        abort_unless((int) $vente->pointDeVente?->entreprise_id === (int) $this->entreprise()->id, 404);
        abort_if(Auth::user()->estAffecteAUnSite() && (int) $vente->point_de_vente_id !== (int) Auth::user()->point_de_vente_id, 404);
        abort_if($vente->type_facture === 'avoir', 404);

        return $vente;
    }

    public function aCompleter(): View
    {
        $entreprise = $this->entreprise();

        return view('admin::ventes.patients-a-completer', [
            'ventes' => PatientsDesVentesService::requeteACompleter((int) $entreprise->id)
                ->when(Auth::user()->estAffecteAUnSite(), fn ($q) => $q->where('point_de_vente_id', Auth::user()->point_de_vente_id))
                ->with('client:id,nom')->orderByDesc('date_vente')->orderByDesc('id')->paginate(30)->withQueryString(),
        ]);
    }

    public function formulaire(string $vente): View
    {
        $vente = $this->facture($vente);
        $examen = PatientsDesVentesService::examiner($vente);
        $lignes = PatientsDesVentesService::lignes((int) $vente->id)
            // Ce qui se déduit sans doute est déjà coché ; rien n'est écrit avant « Enregistrer ».
            ->map(fn ($l) => ['patients' => $examen['lignes'][$l['detail']->id] ?? $l['patients']] + $l);

        $ids = collect($examen['patients'])->merge($lignes->pluck('patients')->flatten())->push($this->designe($vente))->filter()->unique()->values();
        $connus = Client::whereIn('id', $ids)->get(['id', 'nom'])->keyBy('id');

        return view('admin::ventes.patients', [
            'vente' => $vente,
            'lignes' => $lignes,
            'patients' => $ids->map(fn ($id) => $connus->get($id))->filter()->values(),
            'payeur' => $vente->apporteur_id ? null : (int) $vente->client_id,
            'clients' => Client::where('entreprise_id', $vente->pointDeVente->entreprise_id)->where(fn ($q) => $q->whereNull('est_apporteur')->orWhere('est_apporteur', false))
                ->orderBy('nom')->get(['id', 'nom']),
        ]);
    }

    public function enregistrer(Request $request, string $vente): RedirectResponse
    {
        $vente = $this->facture($vente);
        $entreprise = $this->entreprise();
        $donnees = $request->validate([
            'patients' => ['nullable', 'array'], 'patients.*' => ['integer'],
            'retirer' => ['nullable', 'array'], 'retirer.*' => ['integer'],
            'lignes' => ['nullable', 'array'], 'lignes.*' => ['array'], 'lignes.*.*' => ['integer'],
            'nouveau' => ['nullable', 'string', 'max:150'],
        ]);

        DB::transaction(function () use ($vente, $entreprise, $donnees) {
            $payeur = $vente->apporteur_id ? null : (int) $vente->client_id;
            $retires = array_diff(array_map('intval', $donnees['retirer'] ?? []), [$payeur]);
            $patients = array_values(array_diff(
                Client::where('entreprise_id', $entreprise->id)->whereIn('id', $donnees['patients'] ?? [])->pluck('id')->map(fn ($id) => (int) $id)->all(),
                $retires,
            ));
            // L'ordre de saisie, et non celui de la base.
            $patients = array_values(array_intersect(array_map('intval', $donnees['patients'] ?? []), $patients));
            if (trim((string) ($donnees['nouveau'] ?? '')) !== '') {
                $patients[] = app(VenteControleur::class)->tiersParNom($entreprise, preg_replace('/\s+/', ' ', trim($donnees['nouveau'])), false);
            }

            PatientsDesVentesService::poserLesPatients((int) $vente->id, $patients);
            foreach (PatientsDesVentesService::lignes((int) $vente->id) as $l) {
                PatientsDesVentesService::affecter((int) $l['detail']->id,
                    array_intersect(array_map('intval', $donnees['lignes'][$l['detail']->id] ?? []), $patients));
            }
            // Le bénéficiaire d'une facture de prestataire reste l'un de ses
            // patients. Par la table : la pièce elle-même n'a pas changé.
            if ($vente->apporteur_id && $patients !== [] && ! in_array((int) $vente->beneficiaire_id, $patients, true)) {
                DB::table('ventes')->where('id', $vente->id)->update(['beneficiaire_id' => $patients[0]]);
            }
        });

        $this->journaliser('patients_par_acte', 'Vente', (int) $vente->id);

        if (trim((string) ($donnees['nouveau'] ?? '')) !== '') {
            return redirect()->route('admin.ventes.patients', $vente->uuid)->with('succes', 'Patient ajouté. Cochez ce qu\'il a fait.');
        }
        $etat = PatientsDesVentesService::examiner($vente->refresh())['etat'];

        return redirect()->route('admin.ventes.patients_a_completer')->with('succes', 'Facture ' . $vente->numero_facture . ' : '
            . ($etat === PatientsDesVentesService::COMPLETE ? 'chaque acte a ses patients.' : 'enregistré, il reste un acte ou un patient à préciser.'));
    }

    /** Celui que la pièce désigne : le bénéficiaire quand un prestataire paie, le client sinon. */
    private function designe(Vente $vente): int
    {
        return (int) ($vente->apporteur_id ? $vente->beneficiaire_id : $vente->client_id);
    }
}
