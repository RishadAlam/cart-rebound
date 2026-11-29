import type { ReactNode } from 'react';
import { __ } from '@wordpress/i18n';
import { Carts } from './pages/Carts';
import { Dashboard } from './pages/Dashboard';
import { Log } from './pages/Log';
import { Settings } from './pages/Settings';
import { Templates } from './pages/Templates';

export interface AppRoute {
	path: `/${string}`;
	label: string;
	element: ReactNode;
	wide: boolean;
	// Ask for a review only where recovery results are on screen, not over setup work.
	askForReview: boolean;
}

export const routes: AppRoute[] = [
	{
		path: '/',
		label: __('Dashboard', 'cart-rebound'),
		element: <Dashboard />,
		wide: true,
		askForReview: true,
	},
	{
		path: '/carts',
		label: __('Carts', 'cart-rebound'),
		element: <Carts />,
		wide: true,
		askForReview: true,
	},
	{
		path: '/templates',
		label: __('Templates', 'cart-rebound'),
		element: <Templates />,
		wide: false,
		askForReview: false,
	},
	{
		path: '/logs',
		label: __('Log', 'cart-rebound'),
		element: <Log />,
		wide: true,
		askForReview: false,
	},
	{
		path: '/settings',
		label: __('Settings', 'cart-rebound'),
		element: <Settings />,
		wide: false,
		askForReview: false,
	},
];
