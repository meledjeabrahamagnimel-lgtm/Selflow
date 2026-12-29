<?php

namespace Tests\Feature;

use App\Modules\Admin\Modeles\Achat;
use App\Modules\Admin\Modeles\Entreprise;
use App\Modules\Admin\Modeles\Fournisseur;
use App\Modules\Admin\Modeles\PointDeVente;
use App\Modules\Admin\Modeles\PortailFneFactureRecue;
use App\Modules\Admin\Modeles\PortailFneFactureRecueLigne;
use App\Modules\Admin\Modeles\PortailFneImport;
use App\Modules\Admin\Services\ComptabiliteService;
use App\Modules\Admin\Services\ControleAchatsFneService as Controle;
use App\Modules\Admin\Services\EcritureFactureRecueService;
use App\Modules\Admin\Services\ImportFacturesRecuesService;
use App\Modules\Admin\Services\IntegrationFacturePortailService;
use App\Modules\Authentification\Modeles\Utilisateur;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Le contrôle des achats FNE (29/12/2026) : ce qui manque, ce qui est en double, et rien d'écrit. */
class ControleAchatsFneTest extends TestCase
{
    use RefreshDatabase;

    private Entreprise $entreprise;
    private PointDeVente $site;
    private Utilisateur $admin;
    private Fournisseur $fournisseur;
    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-20 10:00:00');

        $this->entreprise = Entreprise::create([
            'nom' => "L'ATELIER FICTIF AUTOMOBILE", 'regime_imposition' => 'RNI', 'adresse' => 'Abidjan',
            'rccm' => 'CI-ABJ-2020-B-1', 'ncc' => '1234567A', 'gerant_fonction' => 'Gérant',
            'secteur_activite' => ['Commerce'], 'modules_actifs' => ['principal', 'ventes', 'stock', 'comptabilite'],
        ]);
        $this->site = PointDeVente::create(['entreprise_id' => $this->entreprise->id, 'nom' => 'Atelier', 'ville' => 'Abidjan', 'commune' => 'Treichville']);
        $this->admin = Utilisateur::create([
            'nom' => 'Test', 'prenom' => 'Admin', 'email' => 'admin@atelier.ci', 'password' => bcrypt('secret-de-test'),
            'role' => 'admin', 'entreprise_id' => $this->entreprise->id, 'point_de_vente_id' => $this->site->id,
        ]);
        Auth::login($this->admin);
        $this->fournisseur = Fournisseur::create(['entreprise_id' => $this->entreprise->id, 'nom' => 'PIECES FICTIVES SARL', 'ncc' => '7654321B']);
    }

    private function piece(float $ttc = 11800, array $champs = [], array $brut = []): PortailFneFactureRecue
    {
        $this->n++;
        $import = PortailFneImport::create([
            'entreprise_id' => $this->entreprise->id, 'login' => '1234567A', 'date_scraping' => now()->toDateString(),
            'type' => ImportFacturesRecuesService::TYPE, 'fichier_nom' => 'releve.json',
            'fichier_empreinte' => hash('sha256', uniqid('', true)), 'statut' => PortailFneImport::STATUT_IMPORTE,
        ]);
        $ht = round($ttc / 1.18, 2);
        $f = PortailFneFactureRecue::create(array_merge([
            'import_id' => $import->id, 'date_scraping' => now()->toDateString(),
            'entreprise_id' => $this->entreprise->id, 'login' => '1234567A', 'reference' => sprintf('7654321B26%09d', $this->n),
            'fne_id' => 'id-' . $this->n, 'token' => 'tok-' . $this->n, 'type' => 'invoice', 'subtype' => 'normal',
            'liste_portail' => 'received', 'date_facture' => '2026-11-10 10:00:00',
            'montant_ht' => $ht, 'montant_tva' => round($ttc - $ht, 2), 'montant_ttc' => $ttc, 'net_a_payer' => $ttc,
            'timbre_fiscal' => 0, 'autres_taxes' => 0, 'moyen_paiement' => 'deferred',
            'statut_rapprochement' => PortailFneFactureRecue::A_RAPPROCHER,
            'emetteur_ncc' => '7654321B', 'emetteur_nom' => 'PIECES FICTIVES SARL',
            'contenu_brut' => array_merge(['paymentMethod' => 'deferred'], $brut),
        ], $champs));
        PortailFneFactureRecueLigne::create([
            'facture_recue_id' => $f->id, 'designation' => 'PLAQUETTES', 'quantite' => 1, 'unite' => 'u',
            'prix_unitaire' => $ht, 'remise' => 0, 'taxes' => [['shortName' => 'TVA', 'amount' => 18]],
        ]);

        return $f->fresh();
    }

    private function integrer(PortailFneFactureRecue $piece): Achat
    {
        $service = app(IntegrationFacturePortailService::class);

        return $service->integrer($service->completes(collect([$piece]))->first(), $this->entreprise, $this->admin->id);
    }

    /** Un achat saisi, avec ses écritures, sans rapprochement automatique. */
    private function saisir(array $champs = []): Achat
    {
        $achat = Achat::sansRapprochementAutomatique(fn () => Achat::create(array_merge([
            'point_de_vente_id' => $this->site->id, 'fournisseur_id' => $this->fournisseur->id, 'numero_facture' => 'ACH-MAIN-' . (++$this->n),
            'date_achat' => '2026-11-10', 'montant_ht' => 10000, 'montant_tva' => 1800, 'montant_ttc' => 11800,
            'statut' => 'Crédit', 'mode_paiement' => 'Crédit', 'etape' => 'Facture', 'type_facture' => 'normale',
        ], $champs)));
        $achat->details()->create(['quantite' => 1, 'prix_unitaire' => $achat->montant_ht, 'libelle_virtuel' => 'PLAQUETTES', 'montant_tva' => $achat->montant_tva, 'montant_ttc' => $achat->montant_ttc, 'unite' => 'u']);
        if ($achat->etape === 'Facture') {
            ComptabiliteService::genererEcrituresAchat($achat->fresh(), 0, 'Crédit');
        }

        return $achat->fresh();
    }

    /** Ce que faisait l'ancien rapprochement : la pièce sort de la liste sur l'achat d'une autre. */
    private function accrocher(PortailFneFactureRecue $piece, Achat $achat): void
    {
        EcritureFactureRecueService::synchroniser($piece);
        $piece->refresh()->update(['achat_id' => $achat->id, 'statut_rapprochement' => PortailFneFactureRecue::RAPPROCHEE]);
        EcritureFactureRecueService::synchroniser($piece->refresh());
    }

    private function controler(): array
    {
        return app(Controle::class)->controler($this->entreprise->fresh());
    }

    public function test_une_facture_accrochee_a_l_achat_d_une_autre_manque(): void
    {
        $bonne = $this->piece(11800);
        $avalee = $this->piece(23600);
        $attente = $this->piece(5900);
        EcritureFactureRecueService::synchroniser($attente);
        $achat = $this->integrer($bonne);
        $this->accrocher($avalee, $achat);

        $r = $this->controler();

        $this->assertSame(Controle::ENTREE, $r['pieces'][$bonne->reference]['case']);
        $this->assertSame(Controle::AVALEE, $r['pieces'][$avalee->reference]['case']);
        $this->assertSame(Controle::ATTENTE, $r['pieces'][$attente->reference]['case']);
        $this->assertCount(3, $r['pieces'], 'Chaque pièce est dans une case, et une seule.');
        $this->assertSame(1, $r['ecritures']['manquantes_hors_compta']);
        $this->assertSame(0, $r['ecritures']['attente_hors_compta']);
        $this->assertSame([], $r['ecritures']['sans']);
        $this->assertSame([], $r['ecritures']['deux_fois']);
        $this->assertSame([], $r['ecritures']['autre_montant']);
        $this->assertSame([], $r['doubles']['certains']);
        $this->assertSame([], $r['doubles']['possibles']);
        // Relevée en novembre, annulée en décembre : l'effet de date reste à part.
        $this->assertSame(1, $r['ecritures']['decalees']['nombre']);
        $this->assertSame([$this->entreprise->id => 1], app(Controle::class)->memeSigneAilleurs());
    }

    public function test_un_achat_saisi_a_la_main_garde_la_piece_au_meme_montant(): void
    {
        $autre = $this->piece(23600);
        $sienne = $this->piece(11800);
        $achat = $this->saisir();
        $this->accrocher($autre, $achat);
        $this->accrocher($sienne, $achat);

        $r = $this->controler();

        $this->assertSame(Controle::ENTREE, $r['pieces'][$sienne->reference]['case']);
        $this->assertSame(Controle::AVALEE, $r['pieces'][$autre->reference]['case']);
    }

    public function test_une_facture_accrochee_a_une_commande_ou_sans_achat_manque(): void
    {
        $commande = $this->piece();
        $this->accrocher($commande, $this->saisir(['etape' => 'Bon de commande']));
        $perdue = $this->piece(5900);
        $perdue->update(['statut_rapprochement' => PortailFneFactureRecue::RAPPROCHEE]);
        $ecartee = $this->piece(5900);
        $ecartee->update(['statut_rapprochement' => PortailFneFactureRecue::ECARTEE]);

        $r = $this->controler();

        $this->assertSame(Controle::AILLEURS, $r['pieces'][$commande->reference]['case']);
        $this->assertSame(Controle::DISPARUE, $r['pieces'][$perdue->reference]['case']);
        $this->assertSame(Controle::ECARTEE, $r['pieces'][$ecartee->reference]['case']);
    }

    public function test_un_avoir_integre_est_entre_un_avoir_seulement_lie_ne_l_est_pas(): void
    {
        $facture = $this->piece();
        $entre = $this->piece(1180, ['subtype' => 'refund'], ['parentReference' => $facture->reference]);
        $achat = $this->integrer($facture);
        $this->integrer($entre);
        $lie = $this->piece(1180, ['subtype' => 'refund', 'achat_id' => $achat->id, 'statut_rapprochement' => PortailFneFactureRecue::RAPPROCHEE]);

        $r = $this->controler();

        $this->assertSame(Controle::ENTREE, $r['pieces'][$facture->reference]['case'], "L'avoir ne prend pas la place de sa facture.");
        $this->assertSame(Controle::ENTREE, $r['pieces'][$entre->reference]['case']);
        $this->assertSame(Controle::AVOIR, $r['pieces'][$lie->reference]['case']);
        $this->assertSame([], $r['ecritures']['sans']);
    }

    public function test_les_doubles(): void
    {
        // Même numéro FNE sur deux achats : certain.
        $piece = $this->piece();
        $achat = $this->integrer($piece);
        $copie = $this->saisir(['numero_facture_fournisseur' => $piece->reference]);
        // Saisi à la main à une autre date, même fournisseur, même montant : possible.
        $fne = $this->integrer($this->piece(35400));
        $main = $this->saisir(['date_achat' => '2026-11-14', 'montant_ht' => 30000, 'montant_tva' => 5400, 'montant_ttc' => 35400]);
        // Deux factures FNE distinctes du même montant : pas un double.
        $this->integrer($this->piece(59000));
        $this->integrer($this->piece(59000));

        $r = $this->controler();

        $this->assertSame([$piece->reference => [$achat->numero_facture, $copie->numero_facture]], $r['doubles']['certains']);
        $this->assertCount(1, $r['doubles']['possibles']);
        $this->assertSame([$main->numero_facture, $fne->numero_facture, 4],
            [$r['doubles']['possibles'][0]['saisi'], $r['doubles']['possibles'][0]['autre'], $r['doubles']['possibles'][0]['jours']]);
    }

    public function test_une_manquante_ressaisie_a_la_main_est_signalee(): void
    {
        $achat = $this->integrer($this->piece(11800));
        $avalee = $this->piece(23600);
        $this->accrocher($avalee, $achat);
        $main = $this->saisir(['date_achat' => '2026-11-12', 'montant_ht' => 20000, 'montant_tva' => 3600, 'montant_ttc' => 23600]);

        $this->assertSame([$avalee->reference => $main->numero_facture], $this->controler()['doubles']['ressaisies']);
    }

    public function test_les_ecritures_absentes_doublees_ou_reprises(): void
    {
        $sans = $this->saisir();
        DB::table('operations')->where('reference_document', $sans->numero_facture)->delete();
        $deux = $this->saisir(['montant_ht' => 20000, 'montant_tva' => 3600, 'montant_ttc' => 23600]);
        ComptabiliteService::genererEcrituresAchat($deux, 0, 'Crédit');
        // Reprise dans les règles : la première est contre-passée.
        $reprise = $this->saisir(['montant_ht' => 30000, 'montant_tva' => 5400, 'montant_ttc' => 35400]);
        ComptabiliteService::contrePasserLaPiece($this->entreprise->id, $reprise->numero_facture, ['FactureAchat', 'ReglementAchat'], ComptabiliteService::TYPE_CONTRE_PASSATION_ACHAT);
        ComptabiliteService::genererEcrituresAchat($reprise, 0, 'Crédit');

        $e = $this->controler()['ecritures'];

        $this->assertSame([$sans->numero_facture], $e['sans']);
        $this->assertSame([$deux->numero_facture], $e['deux_fois']);
        $this->assertSame([], $e['autre_montant']);
    }

    public function test_la_commande_controle_chaque_dossier_du_nom_et_n_ecrit_rien(): void
    {
        $second = Entreprise::create(['nom' => 'ATELIER FICTIF (ANCIEN)', 'regime_imposition' => 'RNI', 'adresse' => 'Abidjan', 'rccm' => 'CI-ABJ-2020-B-2', 'ncc' => '1111111C', 'gerant_fonction' => 'Gérant', 'secteur_activite' => ['Commerce'], 'modules_actifs' => ['principal']]);
        $achat = $this->integrer($this->piece(11800));
        $avalee = $this->piece(23600);
        $this->accrocher($avalee, $achat);

        $ecrit = [];
        DB::listen(function ($q) use (&$ecrit) {
            if (! preg_match('/^\s*(select|pragma|show)\b/i', $q->sql)) {
                $ecrit[] = $q->sql;
            }
        });
        $this->assertSame(0, Artisan::call('portail-fne:controler-achats', ['entreprise' => ['fictif']]));
        $sortie = Artisan::output();

        $this->assertSame([], $ecrit, 'Lecture seule.');
        $this->assertStringContainsString("(n° {$this->entreprise->id}, 1 point(s) de vente)", $sortie);
        $this->assertStringContainsString("(n° {$second->id}, 0 point(s) de vente)", $sortie);
        $this->assertStringContainsString('MANQUANTES : 1 facture(s), 23 600 F', $sortie);
        $this->assertStringContainsString("10/11/2026  {$avalee->reference}  23 600 F  sur {$achat->numero_facture}", $sortie);
        $this->assertStringNotContainsString('PIECES FICTIVES', $sortie, 'Aucun nom de fournisseur.');
        if (getenv('MONTRER_LA_SORTIE')) {
            fwrite(STDERR, $sortie);
        }

        $this->assertSame(1, Artisan::call('portail-fne:controler-achats', ['entreprise' => ['introuvable']]));
    }
}
