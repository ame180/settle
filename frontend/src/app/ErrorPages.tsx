import { useEffect } from 'react'
import { isRouteErrorResponse, Link, useRouteError } from 'react-router'
import { CircleAlert, RefreshCw, SearchX } from 'lucide-react'
import { Trans, useLingui } from '@lingui/react/macro'
import { BackLink } from '@/components/BackLink'
import { PageHeader } from '@/components/PageHeader'
import { StateMessage } from '@/components/StateMessage'
import { Button } from '@/components/ui/button'
import { buttonClassName } from '@/components/ui/button-variants'

function formatRouteError(error: unknown): string | null {
  if (isRouteErrorResponse(error)) {
    return `${error.status} ${error.statusText}`.trim()
  }
  if (error instanceof Error) {
    return error.message ? `${error.name}: ${error.message}` : error.name
  }
  if (typeof error === 'string' && error.length > 0) {
    return error
  }
  return null
}

export function NotFoundPage() {
  const { t } = useLingui()
  return (
    <>
      <PageHeader title={t`Not found`} leading={<BackLink to="/" label={t`Back`} />} />
      <StateMessage
        icon={<SearchX className="size-7.5" aria-hidden="true" />}
        title={t`This page doesn’t exist`}
        description={t`Check the address or go back to your contacts.`}
      >
        <Link to="/" className={buttonClassName({ variant: 'outline', size: 'pill' })}>
          <Trans>Go to contacts</Trans>
        </Link>
      </StateMessage>
    </>
  )
}

export function RouteErrorPage() {
  const { t } = useLingui()
  const error = useRouteError()
  const detail = formatRouteError(error)

  useEffect(() => {
    if (error !== undefined) {
      console.error(error)
    }
  }, [error])

  return (
    <main className="h-full overflow-y-auto">
      <StateMessage
        role="alert"
        icon={<CircleAlert className="size-7.5" aria-hidden="true" />}
        iconClassName="bg-destructive/10 text-destructive"
        title={t`Something went wrong`}
        description={t`Reload the page to try again.`}
      >
        <div className="flex max-w-full flex-col items-center gap-4">
          <Button variant="outline" size="pill" onClick={() => window.location.reload()}>
            <RefreshCw aria-hidden="true" />
            <Trans>Reload</Trans>
          </Button>
          {detail && (
            <p className="max-w-full break-words font-mono text-xs text-muted-foreground">
              {detail}
            </p>
          )}
        </div>
      </StateMessage>
    </main>
  )
}
