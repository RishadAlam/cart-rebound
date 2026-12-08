import { useEffect, useRef } from 'react';
import { Outlet, useLocation } from 'react-router-dom';
import { __ } from '@wordpress/i18n';
import { AdminLink } from './AdminLink';
import { ExternalIcon } from './ExternalIcon';
import { NavIcon } from './NavIcon';
import type { NavIconName } from './NavIcon';
import { OnboardingWizard } from './OnboardingWizard';
import { ReviewPrompt } from './ReviewPrompt';

interface NavItem {
	to: string;
	label: string;
	icon: NavIconName;
	end: boolean;
}

const mainNav: NavItem[] = [
	{
		to: '/',
		label: __('Dashboard', 'cart-rebound'),
		icon: 'dashboard',
		end: true,
	},
	{
		to: '/carts',
		label: __('Carts', 'cart-rebound'),
		icon: 'carts',
		end: false,
	},
	{
		to: '/templates',
		label: __('Templates', 'cart-rebound'),
		icon: 'templates',
		end: false,
	},
	{
		to: '/logs',
		label: __('Log', 'cart-rebound'),
		icon: 'log',
		end: false,
	},
	{
		to: '/settings',
		label: __('Settings', 'cart-rebound'),
		icon: 'settings',
		end: false,
	},
];

const helpNav: NavItem[] = [
	{
		to: '/support',
		label: __('Docs & Support', 'cart-rebound'),
		icon: 'support',
		end: false,
	},
];

const navClass = ({ isActive }: { isActive: boolean }): string =>
	isActive ? 'cr-nav__link is-active' : 'cr-nav__link';

const NavList = ({ items }: { items: NavItem[] }) => (
	<ul className="cr-nav__list">
		{items.map((item) => (
			<li key={item.to}>
				<AdminLink to={item.to} end={item.end} className={navClass}>
					<NavIcon name={item.icon} />
					{item.label}
				</AdminLink>
			</li>
		))}
	</ul>
);

const WIDE_ROUTES = ['/', '/carts', '/logs'];

// Ask for a review only where recovery results are on screen, not over setup work.
const REVIEW_ROUTES = ['/', '/carts'];

const docs = window.CartRebound?.docs ?? {};

// WordPress sizes its sticky admin menu from a page height it measures only on load
// and resize, so re-pin it whenever the app's own height changes.
const useRepinAdminMenu = () => {
	const ref = useRef<HTMLDivElement>(null);

	useEffect(() => {
		const node = ref.current;

		if (!node || !window.jQuery || !('ResizeObserver' in window)) {
			return;
		}

		let frame = 0;
		const observer = new ResizeObserver(() => {
			window.cancelAnimationFrame(frame);
			frame = window.requestAnimationFrame(() => {
				window.jQuery?.(document).trigger('wp-pin-menu');
			});
		});

		observer.observe(node);

		return () => {
			observer.disconnect();
			window.cancelAnimationFrame(frame);
		};
	}, []);

	return ref;
};

const useActiveNavInView = (pathname: string) => {
	const ref = useRef<HTMLElement>(null);

	useEffect(() => {
		const nav = ref.current;
		const active = nav?.querySelector<HTMLElement>('.is-active');

		if (!nav || !active || nav.scrollWidth <= nav.clientWidth) {
			return;
		}

		active.scrollIntoView({ block: 'nearest', inline: 'nearest' });
	}, [pathname]);

	return ref;
};

export const Layout = () => {
	const { pathname } = useLocation();
	const wide = WIDE_ROUTES.includes(pathname);
	const appRef = useRepinAdminMenu();
	const navRef = useActiveNavInView(pathname);
	const docsUrl =
		pathname === '/support' ? null : (docs[pathname] ?? docs['/']);

	return (
		<div ref={appRef} className="cr-app">
			<OnboardingWizard />

			<header className="cr-header">
				<div className="cr-header__text">
					<h1 className="cr-header__title">
						{__('Cart Rebound', 'cart-rebound')}
					</h1>
					<p className="cr-header__subtitle">
						{__(
							'Recover more WooCommerce sales with automated emails, secure recovery links, and clear revenue tracking.',
							'cart-rebound'
						)}
					</p>
				</div>
				{docsUrl && (
					<a
						className="cr-linkbtn cr-header__help"
						href={docsUrl}
						target="_blank"
						rel="noopener noreferrer"
					>
						{__('Help with this page', 'cart-rebound')}
						<ExternalIcon />
						<span className="cr-sr-only">
							{__('(opens in a new tab)', 'cart-rebound')}
						</span>
					</a>
				)}
			</header>

			<div className="cr-shell">
				<nav
					ref={navRef}
					className="cr-nav"
					aria-label={__('Cart Rebound', 'cart-rebound')}
				>
					<NavList items={mainNav} />
					<NavList items={helpNav} />
				</nav>

				<div className={wide ? 'cr-page' : 'cr-page is-narrow'}>
					<ReviewPrompt visible={REVIEW_ROUTES.includes(pathname)} />
					<Outlet />
				</div>
			</div>
		</div>
	);
};
