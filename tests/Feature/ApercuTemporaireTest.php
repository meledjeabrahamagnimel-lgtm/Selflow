<?php

namespace Tests\Feature;

use App\Modules\Admin\Modeles\BrouillonVente;
use App\Modules\Admin\Modeles\Client;
use App\Modules\Admin\Modeles\Entreprise;
use App\Modules\Admin\Modeles\PointDeVente;
use App\Modules\Admin\Modeles\Produit;
use App\Modules\Admin\Modeles\Vente;
use App\Modules\Admin\Modeles\VenteDetail;
use App\Modules\Admin\Modeles\VentePatient;
use App\Modules\Admin\Services\PatientsDesVentesService;
use App\Modules\Authentification\Modeles\Utilisateur;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Qui a fait quel acte (29/12/2026) : plusieurs patients pour un même acte,
 * modification, brouillon, devis, et reprise des anciennes factures.
 */
class ApercuTemporaireTest extends TestCase
{
    use RefreshDatabase;

    private Entreprise $labo;
    private PointDeVente $site;
    private Utilisateur $admin;
    private Client $clinique;
    private Client $aya;
    private Client $ali;
    private Client $eva;
    private Produit $nfs;
    private Produit $glycemie;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->labo, $this->site, $this->admin] = $this->laboratoire('Labo Biologie', 'labo@x.ci');
        $this->clinique = Client::create(['entreprise_id' => $this->labo->id, 'nom' => 'Clinique Sainte Anne']);
        $this->clinique->forceFill(['est_apporteur' => true])->save();
        foreach (['aya' => 'Kouassi Aya', 'ali' => 'Koné Ali', 'eva' => 'Yao Eva'] as $champ => $nom) {
            $this->{$champ} = Client::create(['entreprise_id' => $this->labo->id, 'nom' => $nom]);
        }
        $this->nfs = $this->acte('NFS', 'Numération', 5000);
        $this->glycemie = $this->acte('GLY', 'Glycémie', 2000);
    }

    private function laboratoire(string $nom, string $courriel): array
    {
        $labo = Entreprise::create(['nom' => $nom, 'modules_actifs' => ['principal', 'ventes', 'tiers', 'produits']]);
        $labo->forceFill(['attributions' => ['apporteurs']])->save();
        $site = PointDeVente::create(['entreprise_id' => $labo->id, 'nom' => 'Plateau', 'ville' => 'Abidjan', 'commune' => 'Plateau']);
        $admin = Utilisateur::create(['nom' => 'B', 'prenom' => 'A', 'email' => $courriel, 'password' => bcrypt('x'), 'role' => 'admin', 'statut' => 'actif',
            'entreprise_id' => $labo->id, 'point_de_vente_id' => $site->id]);

        return [$labo, $site, $admin];
    }

    private function acte(string $ref, string $nom, int $prix): Produit
    {
        return Produit::create(['entreprise_id' => $this->labo->id, 'reference' => $ref, 'nom' => $nom, 'type' => 'service',
            'unite' => 'u', 'prix_achat' => 0, 'prix_vente' => $prix, 'taux_tva' => 0]);
    }

    private function ligne(Produit $p, float $qte, array $patients = []): array
    {
        return ['produit_id' => $p->id, 'quantite' => $qte, 'unite' => 'u', 'patients' => array_map(fn ($c) => 'id:' . $c->id, $patients)];
    }

    private function vendre(array $champs): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->admin)->withSession(['point_de_vente_actif_id' => $this->site->id])
            ->post(route('admin.ventes.enregistrer'), array_merge(['date_vente' => now()->toDateString(), 'mode_paiement' => 'Crédit', 'etape' => 'Facture'], $champs));
    }

    private function cles(Client ...$clients): array
    {
        return array_map(fn ($c) => 'id:' . $c->id, $clients);
    }

    /** @return array<string, array<int, string>> acte => patients */
    private function rangement(Vente $vente): array
    {
        return collect(VentePatient::parActe($vente->id))->mapWithKeys(fn ($a) => [$a['acte'] => $a['patients']])->all();
    }

    /** Une facture d'avant : ses patients sont connus, ses lignes ne disent rien. */
    private function ancienne(array $lignes, array $patients, array $plus = [], ?PointDeVente $site = null): Vente
    {
        $ttc = collect($lignes)->sum(fn ($l) => $l[0]->prix_vente * $l[1]);
        $vente = Vente::create($plus + ['point_de_vente_id' => ($site ?? $this->site)->id, 'client_id' => $this->clinique->id, 'apporteur_id' => $this->clinique->id,
            'beneficiaire_id' => $patients[0]->id ?? null, 'numero_facture' => 'ANC-' . uniqid(), 'date_vente' => '2025-11-03', 'mode_paiement' => 'Crédit',
            'montant_ht' => $ttc, 'montant_tva' => 0, 'montant_ttc' => $ttc, 'statut' => 'Crédit', 'etape' => 'Facture']);
        foreach ($lignes as [$p, $qte]) {
            VenteDetail::create(['vente_id' => $vente->id, 'produit_id' => $p->id, 'quantite' => $qte, 'unite' => 'u', 'prix_unitaire' => $p->prix_vente,
                'montant_tva' => 0, 'montant_ttc' => $p->prix_vente * $qte]);
        }
        foreach ($patients as $c) {
            VentePatient::create(['vente_id' => $vente->id, 'client_id' => $c->id]);
        }

        return $vente;
    }

    public function test_apercu(): void
    {
        $d = base_path('apercu'); @mkdir($d);
        $this->vendre(['prestataire_id' => $this->clinique->id, 'patients' => $this->cles($this->aya, $this->ali, $this->eva), 'articles' => [
            $this->ligne($this->nfs, 3, [$this->aya, $this->ali, $this->eva]), $this->ligne($this->glycemie, 1, [$this->ali])]]);
        $v = Vente::sole();
        file_put_contents("$d/facture.html", $this->get(route('admin.ventes.imprimer', $v))->getContent());
        file_put_contents("$d/facture.pdf", $this->get(route('admin.ventes.pdf', $v))->getContent());
        file_put_contents("$d/modifier.html", $this->get(route('admin.ventes.modifier', $v))->getContent());
        file_put_contents("$d/nouvelle.html", $this->get(route('admin.ventes.nouvelle'))->getContent());
        file_put_contents("$d/patients.html", $this->get(route('admin.ventes.patients', $v->uuid))->getContent());
        $this->ancienne([[$this->nfs, 1], [$this->glycemie, 1]], [$this->aya, $this->ali]);
        file_put_contents("$d/liste.html", $this->get(route('admin.ventes.patients_a_completer'))->getContent());
        $this->withoutMockingConsoleOutput()->artisan('selflow:patients-des-factures', ['entreprise' => ['biologie']]);
        file_put_contents("$d/commande.txt", \Illuminate\Support\Facades\Artisan::output());
        $this->assertTrue(true);
    }
}
