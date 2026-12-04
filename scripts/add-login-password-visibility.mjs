import { readFileSync, writeFileSync } from 'node:fs';

const [inputPath, outputPath] = process.argv.slice(2);

if (!inputPath || !outputPath) {
    throw new Error('Usage: node add-login-password-visibility.mjs <input> <output>');
}

let template = readFileSync(inputPath, 'utf8');

if (template.includes('x-on:click="visible = !visible"')) {
    writeFileSync(outputPath, template, { mode: 0o600 });
    process.exit(0);
}

const passwordInputs = [...template.matchAll(/<input\b(?=[^>]*\bid=(["'])password\1)[^>]*>/gs)];
if (passwordInputs.length !== 1) {
    throw new Error(`Expected one password input, found ${passwordInputs.length}`);
}

const input = passwordInputs[0];
const inputTag = input[0];
if (!/\btype=(["'])password\1/.test(inputTag)) {
    throw new Error('Password input does not have the expected password type');
}

const beforeInput = template.slice(0, input.index);
const divTags = [...beforeInput.matchAll(/<div\b[^>]*>/gi)];
const wrapper = divTags.at(-1);
if (!wrapper || !/\bclass=(["'])[^"']*\brelative\b[^"']*\1/i.test(wrapper[0])) {
    throw new Error('Could not identify the relative password input wrapper');
}

let wrapperTag = wrapper[0];
if (/\bx-data\s*=/.test(wrapperTag)) {
    throw new Error('Password wrapper already has Alpine state; refusing to overwrite it');
}
wrapperTag = wrapperTag.replace(/>$/, ' x-data="{ visible: false }">');
template = `${template.slice(0, wrapper.index)}${wrapperTag}${template.slice(wrapper.index + wrapper[0].length)}`;

const currentInput = [...template.matchAll(/<input\b(?=[^>]*\bid=(["'])password\1)[^>]*>/gs)];
if (currentInput.length !== 1) {
    throw new Error('Password input became ambiguous while preparing the toggle');
}

const typeAttribute = currentInput[0][0].match(/(\n[ \t]*)type=(["'])password\2/);
if (!typeAttribute) {
    throw new Error('Could not identify the password input type attribute');
}
const indentation = typeAttribute[1].slice(1);
let updatedInput = currentInput[0][0].replace(
    typeAttribute[0],
    `${typeAttribute[1]}type="password"\n${indentation}x-bind:type="visible ? 'text' : 'password'"`,
);
const classAttribute = updatedInput.match(/\bclass=(["'])(.*?)\1/s);
if (!classAttribute) {
    throw new Error('Password input has no class attribute for eye-button spacing');
}
if (!classAttribute[2].split(/\s+/).includes('pr-12')) {
    const updatedClass = `${classAttribute[2]} pr-12`.trim();
    updatedInput = updatedInput.replace(classAttribute[0], `class=${classAttribute[1]}${updatedClass}${classAttribute[1]}`);
}
template = `${template.slice(0, currentInput[0].index)}${updatedInput}${template.slice(currentInput[0].index + currentInput[0][0].length)}`;

const inputIndex = template.indexOf(updatedInput);
const lockIcons = [...template.slice(inputIndex + updatedInput.length).matchAll(/<i\b[^>]*\bfa-lock\b[^>]*><\/i>/g)];
if (lockIcons.length !== 1) {
    throw new Error(`Expected one lock icon after the password input, found ${lockIcons.length}`);
}

const lockIcon = lockIcons[0];
const toggle = `
                            <button
                                type="button"
                                class="absolute right-4 top-1/2 -translate-y-1/2 text-slate-400 transition-colors hover:text-slate-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-slate-500 dark:hover:text-slate-200"
                                x-on:click="visible = !visible"
                                x-bind:aria-label="visible ? 'Sembunyikan kata sandi' : 'Lihat kata sandi'"
                                x-bind:aria-pressed="visible"
                            >
                                <i class="fas fa-eye" x-show="!visible" aria-hidden="true"></i>
                                <i class="fas fa-eye-slash" x-show="visible" aria-hidden="true"></i>
                                <span class="sr-only" x-text="visible ? 'Sembunyikan kata sandi' : 'Lihat kata sandi'"></span>
                            </button>`;
const insertAt = inputIndex + updatedInput.length + lockIcon.index + lockIcon[0].length;
template = `${template.slice(0, insertAt)}${toggle}${template.slice(insertAt)}`;

writeFileSync(outputPath, template, { mode: 0o600 });
