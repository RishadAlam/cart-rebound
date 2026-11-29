import { existsSync, statSync } from 'node:fs';
import path from 'node:path';

const NAME = 'cart-rebound-overlay';
const BASE_PREFIX = '@base/';

const isFile = (file) => existsSync(file) && statSync(file).isFile();

// Swaps an admin module for the file at the same path under `<CR_OVERLAY_DIR>/admin`, only when
// CR_OVERLAY=true and CR_OVERLAY_DIR are both set. An overlay file imports the module it replaces as `@base/<path>`.
export const overlay = ({ adminDir }) => {
	const overlayDir = process.env.CR_OVERLAY_DIR;

	if (process.env.CR_OVERLAY !== 'true' || !overlayDir) {
		return { name: NAME };
	}

	const overlayAdmin = path.resolve(overlayDir, 'admin');

	return {
		name: NAME,
		enforce: 'pre',
		config: () => ({
			server: { fs: { allow: [path.dirname(adminDir), overlayAdmin] } },
		}),
		async resolveId(source, importer, options) {
			if (source.startsWith(BASE_PREFIX)) {
				return this.resolve(
					path.join(adminDir, source.slice(BASE_PREFIX.length)),
					importer,
					{ ...options, skipSelf: true }
				);
			}

			const resolved = await this.resolve(source, importer, {
				...options,
				skipSelf: true,
			});

			if (!resolved || resolved.external) {
				return resolved;
			}

			const [file, query = ''] = resolved.id.split('?');

			if (!file.startsWith(adminDir + path.sep)) {
				return resolved;
			}

			const shadow = path.join(overlayAdmin, path.relative(adminDir, file));

			if (!isFile(shadow)) {
				return resolved;
			}

			return query ? `${shadow}?${query}` : shadow;
		},
	};
};
