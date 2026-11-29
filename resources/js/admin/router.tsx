import { createMemoryRouter } from 'react-router-dom';
import { Layout } from './components/Layout';
import { routes } from './routes';
import { initialRoute, syncWithAdmin } from './lib/adminPages';

// Routes live in the `page` query arg, not the path, so the router stays in memory.
export const router = createMemoryRouter(
	[
		{
			path: '/',
			element: <Layout />,
			children: routes.map((route) =>
				route.path === '/'
					? { index: true, element: route.element }
					: { path: route.path.slice(1), element: route.element }
			),
		},
	],
	{ initialEntries: [initialRoute()] }
);

syncWithAdmin(router);
