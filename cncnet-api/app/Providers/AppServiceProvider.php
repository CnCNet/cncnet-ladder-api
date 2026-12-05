<?php

namespace App\Providers;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{

	/**
	 * Bootstrap any application services.
	 *
	 * @return void
	 */
	public function boot()
	{
		// Guests run no query; the user model memoises the group lookup per request.
		view()->composer('components.account-deletion-banner', function ($view)
		{
			$guard = Auth::guard('web');
			$view->with('accountDeletionScheduledFor', $guard->check() ? $guard->user()->groupDeletionScheduledFor() : null);
		});
	}

	/**
	 * Register any application services.
	 *
	 * This service provider is a great spot to register your various container
	 * bindings with the application. As you can see, we are registering our
	 * "Registrar" implementation here. You can add your own bindings too!
	 *
	 * @return void
	 */
	public function register()
	{
	}
}
