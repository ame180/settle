import { afterEach, describe, expect, it, vi } from 'vitest'
import { formatDateLabel } from '@/lib/dates'
import indexHtml from '../../index.html?raw'
import { activateLocale, resolveLocale } from './i18n'

const localeCases: [string[], 'en' | 'pl'][] = [
  [['pl-PL', 'en-US'], 'pl'],
  [['de-DE', 'PL'], 'pl'],
  [['en-GB', 'pl'], 'en'],
  [['de-DE'], 'en'],
  [[], 'en'],
]

afterEach(async () => {
  vi.unstubAllGlobals()
  await activateLocale('en')
})

describe('resolveLocale', () => {
  it.each(localeCases)('picks %j as %s', (languages, expected) => {
    expect(resolveLocale(languages)).toBe(expected)
  })
})

describe('index.html inline lang script', () => {
  const inlineScript = indexHtml.match(/<script>([\s\S]*?)<\/script>/)?.[1]

  it.each(localeCases)('sets <html lang> for %j to %s', (languages, expected) => {
    expect(inlineScript).toBeDefined()
    document.documentElement.lang = 'en'
    vi.stubGlobal('navigator', { languages, language: languages[0] ?? '' })
    new Function(inlineScript!)()
    expect(document.documentElement.lang).toBe(expected)
  })
})

describe('activateLocale', () => {
  it('loads the Polish catalog and marks the document language', async () => {
    await activateLocale('pl')
    expect(formatDateLabel('2026-11-05', new Date(2026, 10, 5, 12))).toBe('Dzisiaj')
    expect(document.documentElement.lang).toBe('pl')
  })
})
