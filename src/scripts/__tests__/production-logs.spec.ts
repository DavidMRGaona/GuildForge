import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vitest';

const ROOT = resolve(import.meta.dirname, '../../..');

/** A production file without its comment lines. */
function read(path: string): string {
    return readFileSync(resolve(ROOT, path), 'utf8')
        .split('\n')
        .filter((line) => !/^\s*[#;]/.test(line))
        .join('\n');
}

/** The block logrotate applies to one log file. */
function rotationOf(log: string): string {
    const block = new RegExp(`^${log.replaceAll('.', '\\.')} \\{([^]*?)^\\}`, 'm').exec(
        read('docker/prod/logrotate.conf')
    );
    if (block === null) throw new Error(`No rotation for ${log}`);

    return block[1];
}

/** The logs of the production image (core#1151): no access log, error logs kept 14 days. */
describe('production image logs', () => {
    it('keeps no access log in nginx', () => {
        const server = read('docker/prod/nginx.conf').match(/\baccess_log\b[^;]*;/g);

        expect(server).toEqual(['access_log off;']);
        // The package's own nginx.conf turns one on for every server
        expect(read('Dockerfile.prod')).toMatch(
            /sed -i .*access_log off;.* \/etc\/nginx\/nginx\.conf/
        );
    });

    it('keeps no access log in PHP-FPM', () => {
        // The base image sends one to the container output
        expect(read('docker/prod/php-fpm.conf')).toMatch(/^access\.log = \/dev\/null$/m);
        expect(read('Dockerfile.prod')).toContain(
            'docker/prod/php-fpm.conf /usr/local/etc/php-fpm.d/zz-production.conf'
        );
    });

    it.each([
        ['/var/log/nginx/error.log', 'nginx nginx'],
        ['/var/log/php_errors.log', 'www-data www-data'],
    ])('rotates %s daily and keeps 14 days', (log, owner) => {
        const rotation = rotationOf(log);

        expect(rotation).toMatch(/^\s*daily$/m);
        // Today's file and the 13 before it, as the application log
        expect(rotation).toMatch(/^\s*rotate 13$/m);
        expect(rotation).toMatch(/^\s*maxage 14$/m);
        expect(rotation).toContain(`create 0640 ${owner}`);
    });

    it('tells nginx to reopen its log after rotating it', () => {
        expect(rotationOf('/var/log/nginx/error.log')).toContain('nginx -s reopen');
    });

    it('rotates the PHP error log PHP really writes, which it can write to', () => {
        expect(read('docker/prod/php.ini')).toMatch(/^error_log=\/var\/log\/php_errors\.log$/m);
        // /var/log belongs to root: PHP, as www-data, cannot create the file there
        expect(read('Dockerfile.prod')).toContain(
            'install -o www-data -g www-data -m 0640 /dev/null /var/log/php_errors.log'
        );
    });

    it('has a process that runs the rotation, since a container has no cron', () => {
        expect(read('docker/prod/supervisord.conf')).toMatch(
            /\[program:logrotate\]\ncommand=.*logrotate \/etc\/logrotate\.guildforge\.conf.*sleep 3600/
        );
        expect(read('Dockerfile.prod')).toContain(
            'docker/prod/logrotate.conf /etc/logrotate.guildforge.conf'
        );
        expect(read('Dockerfile.prod')).toMatch(/apk add --no-cache logrotate/);
    });
});
