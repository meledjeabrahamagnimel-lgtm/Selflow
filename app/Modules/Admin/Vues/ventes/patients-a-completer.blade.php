@extends('admin::gabarits.application')
@section('titre', 'Patients par acte')
@section('topbar_titre', 'Ventes · Patients par acte')

@section('contenu')
<div style="display:flex; align-items:center; justify-content:space-between; gap:10px; flex-wrap:wrap; margin-bottom:12px;">
    <h1 style="font-size:20px; margin:0;"><i class="fas fa-user-injured" style="color:var(--primary);"></i> Factures à compléter</h1>
    <a href="{{ route('admin.prestataires_externes.index') }}" class="btn btn-outline btn-sm"><i class="fas fa-arrow-left"></i> Prestataires externes</a>
</div>
<p style="font-size:12.5px; color:var(--text-3); margin:-4px 0 12px;">Ces factures ont des patients, mais un acte n'a personne ou un patient n'a pas d'acte. Ouvrez-les et cochez qui a fait quoi. Les montants, le numéro et la certification de la DGI ne changent pas.</p>

<div data-tableau="liste">
<div class="card" style="padding:0; overflow-x:auto;">
    <table class="table" style="width:100%;">
        <thead><tr><th>Facture</th><th>Date</th><th>Payeur</th><th></th></tr></thead>
        <tbody>
        @forelse($ventes as $v)
            <tr>
                <td><strong>{{ $v->numero_facture }}</strong></td>
                <td style="white-space:nowrap;">{{ $v->date_vente?->format('d/m/Y') }}</td>
                <td>{{ $v->client?->nom ?? '—' }}</td>
                <td style="text-align:right;"><a class="btn btn-primary btn-sm" href="{{ route('admin.ventes.patients', $v->uuid) }}"><i class="fas fa-vials"></i> Qui a fait quoi</a></td>
            </tr>
        @empty
            <tr><td colspan="4" style="text-align:center; color:var(--text-3); padding:20px;">Toutes les factures disent qui a fait quoi.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
<div style="margin-top:12px;">{{ $ventes->links() }}</div>
</div>
@endsection
