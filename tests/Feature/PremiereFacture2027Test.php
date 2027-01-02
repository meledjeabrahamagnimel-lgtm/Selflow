<?php

namespace Tests\Feature;

use App\Modules\Admin\Modeles\Client;
use App\Modules\Admin\Modeles\EcritureComptable;
use App\Modules\Admin\Modeles\Entreprise;
use App\Modules\Admin\Modeles\Periode;
use App\Modules\Admin\Modeles\PointDeVente;
use App\Modules\Admin\Modeles\Produit;
use App\Modules\Admin\Modeles\Vente;
use App\Modules\Admin\Modeles\VentePatient;
use App\Modules\Authentification\Modeles\Utilisateur;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** La première facture de 2027 d'un laboratoire qui n'a encore que l'exercice 2026. */
class PremiereFacture2027Test extends TestCase
{
    use RefreshDatabase;

    private array $decor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-02 09:00:00');
        Http::fake(['*' => Http::response(['success' => true])]);
        $labo = Entreprise::create(['nom' => 'Labo', 'regime_imposition' => 'RNI', 'ncc' => '2601234A', 'adresse' => 'Abidjan',
            'rccm' => 'CI-ABJ-2026-B-1', 'gerant_fonction' => 'Gérant', 'secteur_activite' => ['Santé'],
            'modules_actifs' => ['principal', 'ventes', 'tiers', 'produits', 'comptabilite']]);
        $labo->forceFill(['attributions' => ['apporteurs'], 'comptaflow_mode_deversement' => 'automatique',
            'comptaflow_company_id' => 42, 'comptaflow_sync_status' => 'active'])->save();
        DB::table('entreprises')->where('id', $labo->id)->update(['comptaflow_sync_key' => (new Encrypter(random_bytes(32), 'AES-256-CBC'))->encryptString('cle')]);
        $site = PointDeVente::create(['entreprise_id' => $labo->id, 'nom' => 'Plateau', 'ville' => 'Abidjan', 'commune' => 'Plateau']);
        $admin = Utilisateur::create(['nom' => 'B', 'prenom' => 'A', 'email' => 'labo@x.ci', 'password' => bcrypt('x'), 'role' => 'admin', 'statut' => 'actif',
            'entreprise_id' => $labo->id, 'point_de_vente_id' => $site->id]);
        $acte = Produit::create(['entreprise_id' => $labo->id, 'reference' => 'NFS', 'nom' => 'Numération', 'type' => 'service', 'unite' => 'u',
            'prix_achat' => 0, 'prix_vente' => 5000, 'taux_tva' => 0]);
        Periode::create(['entreprise_id' => $labo->id, 'nom' => 'Période 2026', 'date_debut' => '2026-01-01', 'date_fin' => '2026-12-31', 'est_active' => true]);
        $clinique = Client::create(['entreprise_id' => $labo->id, 'nom' => 'Clinique']);
        $clinique->forceFill(['est_apporteur' => true])->save();
        $cles = collect(['Aya', 'Ali'])->map(fn ($n) => 'id:' . Client::create(['entreprise_id' => $labo->id, 'nom' => $n])->id)->all();
        $this->decor = compact('labo', 'site', 'admin', 'acte', 'clinique', 'cles');
    }

    private function facturer(array $session = []): \Illuminate\Testing\TestResponse
    {
        ['site' => $site, 'admin' => $admin, 'acte' => $acte, 'clinique' => $clinique, 'cles' => $cles] = $this->decor;

        return $this->actingAs($admin->fresh())->withSession(['point_de_vente_actif_id' => $site->id] + $session)
            ->post(route('admin.ventes.enregistrer'), ['date_vente' => now()->toDateString(), 'mode_paiement' => 'Espèces', 'etape' => 'Facture',
                'prestataire_id' => $clinique->id, 'patients' => $cles,
                'articles' => [['produit_id' => $acte->id, 'quantite' => 2, 'unite' => 'u', 'patients' => $cles]]]);
    }

    public function test_la_facture_passe_et_l_exercice_2027_s_ouvre_tout_seul(): void
    {
        $this->facturer()->assertSessionHas('succes')->assertSessionHas('piece_a_imprimer');

        $vente = Vente::withoutGlobalScopes()->sole();
        $this->assertSame('VTE-020127-001', $vente->numero_facture);
        $this->assertSame('2027-01-02', $vente->date_vente->toDateString());
        $this->assertCount(2, collect(VentePatient::parActe($vente->id))->first()['patients']);
        $this->assertSame('2027-01-01', Periode::where('entreprise_id', $this->decor['labo']->id)->where('est_active', true)->sole()->date_debut->toDateString());
        $this->assertGreaterThan(0, EcritureComptable::withoutGlobalScopes()->whereDate('date_ecriture', '2027-01-02')->count());

        $this->get(route('admin.ventes.factures'))->assertOk()->assertSee('VTE-020127-001');
        $this->get(route('admin.ventes.imprimer', [$vente, 'integre' => 1]))->assertOk()->assertSee('Patients par acte')->assertSee('"patients":["Aya","Ali"]', false);
    }

    public function test_avec_2026_affiche_la_facture_s_enregistre_mais_la_liste_la_cache(): void
    {
        $labo = $this->decor['labo'];
        $p2026 = Periode::where('entreprise_id', $labo->id)->sole();
        Periode::create(['entreprise_id' => $labo->id, 'nom' => 'Période 2027', 'date_debut' => '2027-01-01', 'date_fin' => '2027-12-31', 'est_active' => true]);

        $this->facturer(['active_periode_id' => $p2026->id, 'active_periode_nom' => $p2026->nom, 'active_periode_debut' => '2026-01-01', 'active_periode_fin' => '2026-12-31'])
            ->assertSessionHas('succes');

        $this->assertSame(1, Vente::withoutGlobalScopes()->count());
        $this->get(route('admin.ventes.factures'))->assertOk()->assertDontSee('VTE-020127-001');
    }
}
