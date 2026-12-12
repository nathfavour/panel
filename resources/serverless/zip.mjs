// ServerOS: zips a folder for Lambda, following links (pnpm's node_modules)
// and keeping file modes, with nothing but Node itself.
//   node zip.mjs <dir> <out.zip>
import {
    readdirSync,
    readFileSync,
    realpathSync,
    statSync,
    writeFileSync,
} from 'node:fs';
import { join, relative, sep } from 'node:path';
import { crc32, deflateRawSync } from 'node:zlib';

const [root, out] = process.argv.slice(2);
const files = [];
// A linked folder is copied wherever it's linked from (node resolves each
// path on its own); only a link back into its own parents is skipped.
(function walk(dir, parents) {
    const real = realpathSync(dir);
    if (parents.includes(real)) return;
    for (const name of readdirSync(dir).sort()) {
        const path = join(dir, name);
        let info;
        try {
            info = statSync(path);
        } catch {
            continue;
        }
        if (info.isDirectory()) walk(path, [...parents, real]);
        else if (info.isFile())
            files.push([
                relative(root, path).split(sep).join('/'),
                path,
                info.mode,
            ]);
    }
})(root, []);

const chunks = [];
const central = [];
let offset = 0;
for (const [name, path, mode] of files) {
    const data = readFileSync(path);
    const packed = deflateRawSync(data, { level: 6 });
    const stored = packed.length >= data.length;
    const body = stored ? data : packed;
    const crc = crc32(data);
    const nameBytes = Buffer.from(name, 'utf8');
    const local = Buffer.alloc(30);
    local.writeUInt32LE(0x04034b50, 0);
    local.writeUInt16LE(20, 4);
    local.writeUInt16LE(0x0800, 6);
    local.writeUInt16LE(stored ? 0 : 8, 8);
    local.writeUInt32LE(0, 10);
    local.writeUInt32LE(crc, 14);
    local.writeUInt32LE(body.length, 18);
    local.writeUInt32LE(data.length, 22);
    local.writeUInt16LE(nameBytes.length, 26);
    local.writeUInt16LE(0, 28);
    const entry = Buffer.alloc(46);
    entry.writeUInt32LE(0x02014b50, 0);
    entry.writeUInt16LE((3 << 8) | 20, 4);
    entry.writeUInt16LE(20, 6);
    entry.writeUInt16LE(0x0800, 8);
    entry.writeUInt16LE(stored ? 0 : 8, 10);
    entry.writeUInt32LE(0, 12);
    entry.writeUInt32LE(crc, 16);
    entry.writeUInt32LE(body.length, 20);
    entry.writeUInt32LE(data.length, 24);
    entry.writeUInt16LE(nameBytes.length, 28);
    entry.writeUInt32LE(((mode & 0xffff) << 16) >>> 0, 38);
    entry.writeUInt32LE(offset, 42);
    chunks.push(local, nameBytes, body);
    central.push(entry, nameBytes);
    offset += local.length + nameBytes.length + body.length;
}
const directory = Buffer.concat(central);
const end = Buffer.alloc(22);
end.writeUInt32LE(0x06054b50, 0);
end.writeUInt16LE(files.length, 8);
end.writeUInt16LE(files.length, 10);
end.writeUInt32LE(directory.length, 12);
end.writeUInt32LE(offset, 16);
writeFileSync(out, Buffer.concat([...chunks, directory, end]));
console.log(
    `Zipped ${files.length} files, ${(offset / 1048576).toFixed(1)} MB`,
);
