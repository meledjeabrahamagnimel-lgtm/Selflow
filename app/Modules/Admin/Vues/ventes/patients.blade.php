@extends('admin::gabarits.application')
@section('titre', 'Qui a fait quoi')
@section('topbar_titre', 'Ventes · Patients par acte')

@section('contenu')
<div style="display:flex; align-items:center; justify-content:space-between; gap:10px; flex-wrap:wrap; margin-bottom:12px;">
    <h1 style="font-size:20px; margin:0;"><i class="fas fa-vials" style="color:var(--primary);"></i> Facture {{ $vente->numero_facture }}</h1>
    <a href="{{ route('admin.ventes.patients_a_completer') }}" class="btn btn-outline btn-sm"><i class="fas fa-arrow-left"></i> Factures à compléter</a>
</div>
<p style="font-size:12.5px; color:var(--text-3); margin:-4px 0 12px;">
    {{ $vente->client?->nom }} · {{ $vente->date_vente?->format('d/m/Y') }}. Sous chaque acte, cochez les patients qui l'ont fait. Les montants, le numéro et la certification de la DGI ne changent pas.
</p>

<form method="POST" action="{{ route('admin.ventes.patients.enregistrer', $vente->uuid) }}" style="max-width:720px;">
    @csrf
    @foreach($patients as $p)<input type="hidden" name="patients[]" value="{{ $p->id }}">@endforeach

    @foreach($lignes as $l)
    <fieldset class="card" style="padding:14px 16px; margin:0 0 12px; min-width:0;">
        <legend style="float:left; width:100%; padding:0; margin-bottom:6px; font-size:13.5px; font-weight:800; color:var(--primary); text-transform:uppercase;">
            {{ \App\Modules\Admin\Services\PatientsDesVentesService::nomDeLActe($l['detail']) }}
            <span style="font-weight:600; color:var(--text-3); text-transform:none;">× {{ (float) $l['detail']->quantite }}</span>
        </legend>
        <div style="clear:both;">
        @forelse($patients as $p)
            <label style="display:flex; align-items:center; gap:8px; padding:4px 0 4px 8px; font-size:13.5px; cursor:pointer;">
                <input type="checkbox" name="lignes[{{ $l['detail']->id }}][]" value="{{ $p->id }}" @checked(in_array((int) $p->id, $l['patients'], true))> {{ $p->nom }}
            </label>
        @empty
            <span style="font-size:12.5px; color:var(--text-3);">Aucun patient sur cette facture : ajoutez-le ci-dessous.</span>
        @endforelse
        </div>
    </fieldset>
    @endforeach

    <div class="card" style="padding:14px 16px; margin-bottom:12px;">
        <label class="form-label" for="nouveauPatient">Ajouter un patient à la facture</label>
        <div style="display:flex; gap:8px;">
            <input type="text" id="nouveauPatient" name="nouveau" list="clientsConnus" class="form-control" maxlength="150" autocomplete="off" placeholder="Nom du patient">
            <button type="submit" class="btn btn-outline"><i class="fas fa-plus"></i> Ajouter</button>
        </div>
        <datalist id="clientsConnus">@foreach($clients as $c)<option value="{{ $c->nom }}"></option>@endforeach</datalist>
        @if($patients->count() > 1)
        <details style="margin-top:10px; font-size:12.5px;">
            <summary style="cursor:pointer;">Retirer un patient de cette facture</summary>
            @foreach($patients as $p)
                @continue($payeur === (int) $p->id)
                <label style="display:flex; align-items:center; gap:8px; padding:4px 0 4px 8px;"><input type="checkbox" name="retirer[]" value="{{ $p->id }}"> {{ $p->nom }}</label>
            @endforeach
        </details>
        @endif
    </div>

    <button type="submit" class="btn btn-primary"><i class="fas fa-check"></i> Enregistrer</button>
</form>
@endsection
