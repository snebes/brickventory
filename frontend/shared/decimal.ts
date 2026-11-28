// Exact decimal handling shared by every monetary form and display.
function round(value: string, scale: number): string {
    const negative = value.startsWith('-')
    const [whole = '0', fraction = ''] = value.replace(/^-/, '').split('.')
    const digits = fraction.padEnd(scale + 1, '0')
    let amount = BigInt(whole || '0') * 10n ** BigInt(scale) + BigInt(digits.slice(0, scale) || '0')
    if (digits[scale]! >= '5') amount++
    const formatted = amount.toString().padStart(scale + 1, '0')
    return `${negative && amount !== 0n ? '-' : ''}${formatted.slice(0, -scale)}.${formatted.slice(-scale)}`
}
export function normalizeDecimal(value: unknown, signed = false): string {
    const text = String(value ?? '')
    const pattern = signed ? /^-?(?:\d{1,10}(?:\.\d{1,10})?|\.\d{1,10})$/ : /^(?:\d{1,10}(?:\.\d{1,10})?|\.\d{1,10})$/
    if (!pattern.test(text)) throw new Error('Enter a decimal with at most 10 integer and 10 decimal places.')
    let result = round(text, 4)
    if (result.replace(/^-/, '').split('.')[0]!.length > 10)
        throw new Error('The rounded amount exceeds the supported limit.')
    while (result.endsWith('0') && result.split('.')[1]!.length > 2) result = result.slice(0, -1)
    return result
}
export function displayDecimal(value: unknown): string {
    const text = String(value ?? '')
    return /^-?(?:\d+(?:\.\d{1,10})?|\.\d{1,10})$/.test(text) ? round(round(text, 4), 2) : text
}
export function currencyDecimal(value: unknown, currency: string): string {
    const text = displayDecimal(value)
    if (!/^-?\d+\.\d{2}$/.test(text)) return `${text} ${currency}`
    const negative = text.startsWith('-')
    const [whole, fraction] = text.replace(/^-/, '').split('.')
    const integer = negative && whole === '0' ? -0 : BigInt(`${negative ? '-' : ''}${whole}`)
    try {
        return new Intl.NumberFormat('en-US', {
            style: 'currency',
            currency,
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
        })
            .formatToParts(integer)
            .map((part) => (part.type === 'fraction' ? fraction : part.value))
            .join('')
    } catch {
        return `${text} ${currency}`
    }
}

export function decimalProduct(rate: unknown, quantity: number): string {
    if (!Number.isSafeInteger(quantity) || quantity < 0) throw new Error('Enter a nonnegative whole quantity.')
    const [whole, fraction = ''] = normalizeDecimal(rate).split('.')
    const amount = (BigInt(whole!) * 10000n + BigInt(fraction.padEnd(4, '0'))) * BigInt(quantity)
    const digits = amount.toString().padStart(5, '0')
    return `${digits.slice(0, -4)}.${digits.slice(-4)}`
}
