@extends('layouts.adminlte')

@section('body_classes')
    @if(isset($view_name)){{ $view_name }}@endif
@endsection

@section('content')
<div class="content-wrapper">
    <section class="content-header">
        <h1>Courses Accounts</h1>
        <p>Accounts registered in BigByte Courses.</p>
    </section>

    <section class="content">
        <form method="GET" action="{{ url('bigbyte-app/courses') }}" class="form-inline" style="margin-bottom: 16px;">
            <div class="input-group" style="max-width: 520px; width: 100%;">
                <label class="sr-only" for="courses-account-search">Search Courses accounts</label>
                <input id="courses-account-search" type="search" name="search" class="form-control" value="{{ $search }}" placeholder="Search name or email" maxlength="100">
                <span class="input-group-btn"><button class="btn btn-primary" type="submit"><i class="fa fa-search"></i> Search</button></span>
            </div>
        </form>

        @if($loadError)
            <div class="alert alert-warning">{{ $loadError }}</div>
        @else
            <div class="box box-primary">
                <div class="box-header with-border">
                    <h3 class="box-title">{{ (int) $pagination['total'] }} accounts</h3>
                </div>
                <div class="box-body table-responsive no-padding">
                    <table class="table table-hover">
                        <thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Email status</th><th>Created</th></tr></thead>
                        <tbody>
                        @forelse($accounts as $account)
                            <tr>
                                <td>{{ isset($account['name']) ? $account['name'] : '—' }}</td>
                                <td>{{ isset($account['email']) ? $account['email'] : '—' }}</td>
                                <td><span class="label label-default">{{ isset($account['role']) ? ucfirst($account['role']) : 'Student' }}</span></td>
                                <td>
                                    @if(!empty($account['email_verified']))
                                        <span class="label label-success">Verified</span>
                                    @else
                                        <span class="label label-warning">Unverified</span>
                                    @endif
                                </td>
                                <td>{{ !empty($account['created_at']) ? $account['created_at'] : '—' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-center text-muted">No Courses accounts found.</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
                @if((int) $pagination['last_page'] > 1)
                    <div class="box-footer text-center">
                        @if((int) $pagination['current_page'] > 1)
                            <a class="btn btn-default" href="{{ url('bigbyte-app/courses') . '?' . http_build_query(['search' => $search, 'page' => (int) $pagination['current_page'] - 1]) }}">Previous</a>
                        @endif
                        <span style="margin: 0 12px;">Page {{ (int) $pagination['current_page'] }} of {{ (int) $pagination['last_page'] }}</span>
                        @if((int) $pagination['current_page'] < (int) $pagination['last_page'])
                            <a class="btn btn-default" href="{{ url('bigbyte-app/courses') . '?' . http_build_query(['search' => $search, 'page' => (int) $pagination['current_page'] + 1]) }}">Next</a>
                        @endif
                    </div>
                @endif
            </div>
        @endif
    </section>
</div>
@endsection
