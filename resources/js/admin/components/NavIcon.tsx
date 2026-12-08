export type NavIconName =
	'dashboard' | 'carts' | 'templates' | 'log' | 'settings' | 'support';

const paths: Record<NavIconName, string> = {
	dashboard: 'M3 13.5V9m3.33 4.5V6m3.34 7.5V8.5M13 13.5V3.5',
	carts: 'M2 2.5h1.6l1.5 7.6a1 1 0 0 0 1 .8h5.5a1 1 0 0 0 1-.76L13.7 5H4.2M6.5 13.5h.01m4.99 0h.01',
	templates:
		'M2.5 4.5a1 1 0 0 1 1-1h9a1 1 0 0 1 1 1v7a1 1 0 0 1-1 1h-9a1 1 0 0 1-1-1v-7Zm0 .5L8 8.75 13.5 5',
	log: 'M6 4h7.5M6 8h7.5M6 12h7.5M2.5 4h.01M2.5 8h.01M2.5 12h.01',
	settings: 'M2.5 4.5h6m3 0h2M2.5 11.5h2m3 0h6M10 3v3m-4 4v3',
	support:
		'M8 14a6 6 0 1 0 0-12 6 6 0 0 0 0 12Zm0-3a3 3 0 1 0 0-6 3 3 0 0 0 0 6Zm-4.24 1.24 2.12-2.12m4.24-4.24 2.12-2.12m0 8.48-2.12-2.12M5.88 5.88 3.76 3.76',
};

export const NavIcon = ({ name }: { name: NavIconName }) => (
	<svg viewBox="0 0 16 16" fill="none" aria-hidden="true">
		<path
			d={paths[name]}
			stroke="currentColor"
			strokeWidth="1.4"
			strokeLinecap="round"
			strokeLinejoin="round"
		/>
	</svg>
);
