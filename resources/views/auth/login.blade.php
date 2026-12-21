@extends('layouts.guest')
@section('body_classes')
@if(isset($view_name)){{$view_name}}@endif hold-transition login-page
@endsection

@section('header_style_postload')
<link rel="stylesheet" href="{{ url('/') }}/assets/plugins/iCheck/square/blue.css">
<style>
  .login-password-toggle { min-width: 42px; height: 34px; }
</style>
@endsection


@section('content')
<div class="login-box">
  <div class="login-logo">
    <a href="{{ url('/') }}">Bigbyte Aqua Ventures</a>
  </div>
  <!-- /.login-logo -->
  <div class="login-box-body">
    <p class="login-box-msg">Sign In</p>
    
    @if($errors->any())
    <div class="alert alert-warning">
        <button type="button" class="close" data-dismiss="alert" aria-hidden="true">×</button>
        {{$errors->first()}}
    </div>      
    @endif

    <form action="{{ url('/login') }}" method="post" role="form" >
      {{ csrf_field() }}
      <input type="hidden" name="_form_origin" value="login">
      <div class="form-group{{ $errors->has('email') ? ' has-error' : '' }} has-feedback">
        <input type="email" class="form-control" placeholder="Email" name="email" value="{{ old('email') }}">
        <span class="glyphicon glyphicon-envelope form-control-feedback"></span>
        @if ($errors->has('email'))
            <span class="help-block">
                <strong>{{ $errors->first('email') }}</strong>
            </span>
        @endif
      </div>
      
      <div class="form-group{{ $errors->has('password') ? ' has-error' : '' }} has-feedback">
        <div class="input-group">
          <input type="password" class="form-control" placeholder="Password" name="password" id="login-password">
          <span class="input-group-btn">
            <button type="button" class="btn btn-default login-password-toggle" aria-label="Show password" aria-pressed="false" title="Show password">
              <span class="glyphicon glyphicon-eye-open" aria-hidden="true"></span>
            </button>
          </span>
        </div>
        @if ($errors->has('password'))
            <span class="help-block">
                <strong>{{ $errors->first('password') }}</strong>
            </span>
        @endif
      </div>
      
      <div class="row">
        <div class="col-xs-8">
          <div class="checkbox icheck">
            <label>
              <input type="checkbox" name="remember"> Remember Me
            </label>
          </div>
        </div>
        <!-- /.col -->
        <div class="col-xs-4">
          <button type="submit" class="btn btn-primary btn-block btn-flat">Sign In</button>
        </div>
        <!-- /.col -->
      </div>
    </form>

    <a href="{{ url('/password/reset') }}">I forgot my password</a><br>
   <!-- <a href="{{ url('/register') }}" class="text-center">Register a new membership</a>-->

  </div>
  <!-- /.login-box-body -->
</div>
@endsection


@section('footer_script')
<script src="{{ url('/') }}/assets/plugins/iCheck/icheck.min.js"></script>
<script>
  $(function () {
    $('input').iCheck({
      checkboxClass: 'icheckbox_square-blue',
      radioClass: 'iradio_square-blue',
      increaseArea: '20%' // optional
    });

    $('.login-password-toggle').on('click', function () {
      var password = $('#login-password');
      var showPassword = password.attr('type') === 'password';
      var label = showPassword ? 'Hide password' : 'Show password';

      password.attr('type', showPassword ? 'text' : 'password');
      $(this)
        .attr('aria-label', label)
        .attr('aria-pressed', showPassword ? 'true' : 'false')
        .attr('title', label)
        .find('.glyphicon')
        .toggleClass('glyphicon-eye-open', !showPassword)
        .toggleClass('glyphicon-eye-close', showPassword);
    });
  });
</script>
@endsection
