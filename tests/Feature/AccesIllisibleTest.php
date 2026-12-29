<?php

namespace Tests\Feature;

use App\Jobs\DeverserOperationComptaflow;
use App\Jobs\NormaliserFactureFne;
use App\Modules\Admin\Modeles\Client;
use App\Modules\Admin\Modeles\EcritureComptable;
use App\Modules\Admin\Modeles\Entreprise;
use App\Modules\Admin\Modeles\FneCredential;
use App\Modules\Admin\Modeles\Operation;
use App\Modules\Admin\Modeles\PointDeVente;
use App\Modules\Admin\Modeles\Produit;
use App\Modules\Admin\Modeles\Vente;
use App\Modules\Admin\Modeles\VentePatient;
use App\Modules\Authentification\Modeles\Utilisateur;
use App\Modules\Authentification\Regles\Habilitations;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Panne SF-261229-92A35C (29/12/2026) : sur une copie de la base, la clé de
 * liaison Comptaflow est chiffrée avec l'APP_KEY d'un autre serveur. Valider
 * une facture la lisait, « The MAC is invalid. », et la vente s'annulait.
 */
class AccesIllisibleTest extends TestCase
{
    use RefreshDatabase;

    private Entreprise $labo;
    private PointDeVente $site;
    private Utilisateur $admin;
    private Utilisateur $superadmin;
    private Produit $nfs;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response(['success' => true])]);
        $this->labo = Entreprise::create(['nom' => 'Labo Biologie', 'regime_imposition' => 'RNI', 'ncc' => '2601234A', 'adresse' => 'Abidjan',
            'rccm' => 'CI-ABJ-2026-B-1', 'gerant_fonction' => 'Gérant', 'secteur_activite' => ['Santé'],
            'modules_actifs' => ['principal', 'ventes', 'tiers', 'produits', 'comptabilite']]);
        $this->labo->forceFill(['attributions' => ['apporteurs'], 'comptaflow_mode_deversement' => 'automatique',
            'comptaflow_company_id' => 42, 'comptaflow_sync_status' => 'active'])->save();
        $this->site = PointDeVente::create(['entreprise_id' => $this->labo->id, 'nom' => 'Plateau', 'ville' => 'Abidjan', 'commune' => 'Plateau']);
        $this->admin = Utilisateur::create(['nom' => 'B', 'prenom' => 'A', 'email' => 'labo@x.ci', 'password' => bcrypt('x'), 'role' => 'admin', 'statut' => 'actif',
            'entreprise_id' => $this->labo->id, 'point_de_vente_id' => $this->site->id]);
        $this->superadmin = Utilisateur::create(['nom' => 'S', 'prenom' => 'S', 'email' => 'super@x.ci', 'password' => bcrypt('secret-de-test'), 'role' => 'superadmin',
            'habilitations' => Habilitations::PLATEFORME]);
        $this->nfs = Produit::create(['entreprise_id' => $this->labo->id, 'reference' => 'NFS', 'nom' => 'Numération', 'type' => 'service',
            'unite' => 'u', 'prix_achat' => 0, 'prix_vente' => 5000, 'taux_tva' => 0]);
    }

    /** Ce qu'une base recopiée contient : chiffré avec la clé d'un autre serveur. */
    private function dunAutreServeur(string $valeur): string
    {
        return (new Encrypter(random_bytes(32), 'AES-256-CBC'))->encryptString($valeur);
    }

    private function cleComptaflowIllisible(): string
    {
        $chiffre = $this->dunAutreServeur('cptf_live_abcd');
        DB::table('entreprises')->where('id', $this->labo->id)->update(['comptaflow_sync_key' => $chiffre]);

        return $chiffre;
    }

    private function acces(array $brut, string $statut = 'test'): FneCredential
    {
        $acces = FneCredential::create(['entreprise_id' => $this->labo->id, 'statut' => $statut, 'ncc_associe' => '2601234A']);
        DB::table('fne_credentials')->where('id', $acces->id)->update($brut);

        return $acces->fresh();
    }

    private function vendre(array $champs = [], array $ligne = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->admin->fresh())->withSession(['point_de_vente_actif_id' => $this->site->id])
            ->post(route('admin.ventes.enregistrer'), array_merge(['date_vente' => now()->toDateString(), 'mode_paiement' => 'Espèces', 'etape' => 'Facture',
                'articles' => [array_merge(['produit_id' => $this->nfs->id, 'quantite' => 1, 'unite' => 'u'], $ligne)]], $champs));
    }

    public function test_une_cle_comptaflow_illisible_ne_bloque_plus_la_facture(): void
    {
        $chiffre = $this->cleComptaflowIllisible();
        Queue::fake();

        $this->vendre()->assertRedirect()->assertSessionHas('succes');

        $this->assertSame(1, Vente::count());
        $this->assertGreaterThan(0, Operation::withoutGlobalScopes()->count(), 'Les écritures sont faites.');
        $this->assertSame(0, EcritureComptable::withoutGlobalScopes()->where('comptaflow_sync_status', 'synced')->count());
        Queue::assertNotPushed(DeverserOperationComptaflow::class);
        $this->assertSame($chiffre, DB::table('entreprises')->where('id', $this->labo->id)->value('comptaflow_sync_key'),
            'La clé stockée reste telle quelle : une APP_KEY remise en place la relit.');
    }

    public function test_avec_une_cle_lisible_les_ecritures_partent_comme_avant(): void
    {
        $this->labo->forceFill(['comptaflow_sync_key' => 'cptf_live_abcd'])->save();
        Queue::fake();

        $this->vendre()->assertSessionHas('succes');

        Queue::assertPushed(DeverserOperationComptaflow::class);
    }

    public function test_la_facture_avec_patients_s_enregistre_et_range_les_patients(): void
    {
        $this->cleComptaflowIllisible();
        $clinique = Client::create(['entreprise_id' => $this->labo->id, 'nom' => 'Clinique']);
        $clinique->forceFill(['est_apporteur' => true])->save();
        $aya = Client::create(['entreprise_id' => $this->labo->id, 'nom' => 'Aya']);
        $ali = Client::create(['entreprise_id' => $this->labo->id, 'nom' => 'Ali']);
        $cles = ['id:' . $aya->id, 'id:' . $ali->id];

        $this->vendre(['prestataire_id' => $clinique->id, 'patients' => $cles], ['quantite' => 2, 'patients' => $cles])
            ->assertSessionHas('succes');

        $actes = VentePatient::parActe(Vente::firstOrFail()->id);
        $this->assertCount(1, $actes);
        $this->assertCount(2, collect($actes)->first()['patients']);
    }

    public function test_la_facture_s_enregistre_aussi_sans_la_table_des_patients_par_ligne(): void
    {
        $this->cleComptaflowIllisible();
        Schema::dropIfExists('vente_detail_patients');

        $this->vendre()->assertSessionHas('succes');

        $this->assertSame(1, Vente::count());
    }

    public function test_un_acces_fne_illisible_laisse_la_facture_a_normaliser(): void
    {
        $this->acces(['cle_test' => $this->dunAutreServeur('fne_test_123456')]);
        Queue::fake();

        $this->vendre()->assertSessionHas('succes');

        $this->assertSame(1, Vente::count());
        Queue::assertNotPushed(NormaliserFactureFne::class);
        $this->assertSame('acces_a_verifier', $this->labo->fresh()->etatConnexionFne()['code']);
    }

    public function test_une_cle_reelle_illisible_n_est_jamais_remplacee_par_la_cle_de_test(): void
    {
        $acces = FneCredential::create(['entreprise_id' => $this->labo->id, 'statut' => 'validee', 'cle_test' => 'fne_test_123456']);
        DB::table('fne_credentials')->where('id', $acces->id)->update(['cle_reelle' => $this->dunAutreServeur('fne_live_123456')]);

        $this->assertNull($acces->fresh()->cleActive());
        $this->assertFalse($this->labo->fresh()->peutNormaliser());
    }

    public function test_une_vente_annulee_ne_laisse_ni_facture_ni_envoi_a_la_dgi(): void
    {
        config(['queue.default' => 'database']);
        FneCredential::create(['entreprise_id' => $this->labo->id, 'statut' => 'test', 'cle_test' => 'fne_test_123456']);
        Operation::creating(function () {
            throw new \RuntimeException('panne pendant les écritures');
        });

        $this->vendre()->assertStatus(500);

        $this->assertSame(0, Vente::count());
        $this->assertSame(0, DB::table('jobs')->count(), 'L\'envoi préparé dans la transaction disparaît avec elle.');
        Http::assertNothingSent();
    }

    public function test_les_ecrans_s_ouvrent_et_disent_que_la_liaison_est_a_refaire(): void
    {
        $this->cleComptaflowIllisible();
        $this->acces(['cle_test' => $this->dunAutreServeur('fne_test_123456'), 'acces_mot_de_passe' => $this->dunAutreServeur('mdp')]);

        $this->assertFalse($this->labo->fresh()->liaisonComptaflowActive());
        $this->assertTrue($this->labo->fresh()->liaisonComptaflowARefaire());

        $this->actingAs($this->admin->fresh())->withSession(['point_de_vente_actif_id' => $this->site->id]);
        $this->get(route('admin.entreprise.parametres'))->assertOk()->assertSee('Liaison à refaire');

        $this->actingAs($this->superadmin);
        $this->get(route('superadmin.liaisons.index'))->assertOk()->assertSee('À refaire');
        $this->get(route('superadmin.fne.index'))->assertOk();
    }

    public function test_l_acces_illisible_se_remplace_depuis_l_ecran(): void
    {
        $this->cleComptaflowIllisible();
        $this->acces(['cle_test' => $this->dunAutreServeur('fne_test_ancienne')]);

        $this->actingAs($this->superadmin)->post(route('superadmin.fne.cle_test', $this->labo), ['cle_test' => 'fne_test_nouvelle', 'mot_de_passe' => 'secret-de-test'])
            ->assertSessionHas('success');
        $this->assertSame('fne_test_nouvelle', $this->labo->fresh()->fneCredential->cle_test);

        $labo = $this->labo->fresh();
        $labo->comptaflow_sync_key = 'cptf_live_neuve';
        $labo->save();
        $this->assertTrue($labo->fresh()->liaisonComptaflowActive());
        $this->assertFalse($labo->fresh()->liaisonComptaflowARefaire());
    }
}
