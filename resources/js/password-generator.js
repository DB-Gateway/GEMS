const groups = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnopqrstuvwxyz', '23456789', '!@#$%&*?'];

function randomIndex(limit) {
    const max = 256 - (256 % limit);
    const byte = new Uint8Array(1);
    do {
        globalThis.crypto.getRandomValues(byte);
    } while (byte[0] >= max);
    return byte[0] % limit;
}

export function generateTemporaryPassword() {
    const alphabet = groups.join('');
    const password = groups.map((group) => group[randomIndex(group.length)]);
    while (password.length < 20) password.push(alphabet[randomIndex(alphabet.length)]);
    for (let index = password.length - 1; index > 0; index--) {
        const swap = randomIndex(index + 1);
        [password[index], password[swap]] = [password[swap], password[index]];
    }
    return password.join('');
}
