import { createMemoryRouter } from 'react-router-dom';
import { Layout } from './components/Layout';
import { Carts } from './pages/Carts';
import { Dashboard } from './pages/Dashboard';
import { Log } from './pages/Log';
import { Settings } from './pages/Settings';
import { Support } from './pages/Support';
import { Templates } from './pages/Templates';
import { initialRoute, syncWithAdmin } from './lib/adminPages';

// Routes live in the `page` query arg, not the path, so the router stays in memory.
export const router = createMemoryRouter(
	[
		{
			path: '/',
			element: <Layout />,
			children: [
				{ index: true, element: <Dashboard /> },
				{ path: 'carts', element: <Carts /> },
				{ path: 'templates', element: <Templates /> },
				{ path: 'logs', element: <Log /> },
				{ path: 'settings', element: <Settings /> },
				{ path: 'support', element: <Support /> },
			],
		},
	],
	{ initialEntries: [initialRoute()] }
);

syncWithAdmin(router);
