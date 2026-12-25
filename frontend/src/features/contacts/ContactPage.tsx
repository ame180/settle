import { useState } from 'react'
import { Link, useLocation, useParams } from 'react-router'
import { Activity, CircleCheck, Pencil } from 'lucide-react'
import { Trans, useLingui } from '@lingui/react/macro'
import { useActivity } from '@/api/activity'
import { useMe } from '@/api/auth'
import { useContact } from '@/api/contacts'
import type { ActivityItem, ContactListItem } from '@/api/types'
import { AddExpenseButton } from '@/components/AddExpenseButton'
import { BackLink } from '@/components/BackLink'
import { PageHeader } from '@/components/PageHeader'
import { PersonAvatar } from '@/components/PersonAvatar'
import { LoadError } from '@/components/LoadError'
import { StateMessage } from '@/components/StateMessage'
import { Button } from '@/components/ui/button'
import { buttonClassName } from '@/components/ui/button-variants'
import { formatShortDate } from '@/lib/dates'
import { addExpenseWithPath, contactSecondaryLine, settleUpPath } from '@/lib/contact'
import { getShortName } from '@/lib/person'
import { balanceDirection, balanceTextClassName, findPlnAmount, formatPln } from '@/lib/money'
import { Skeleton } from '@/components/ui/skeleton'
import { cn } from '@/lib/utils'
import { ActivityListFooter } from '@/features/activity/ActivityListFooter'
import { ActivityRow, ActivityRowSkeleton } from '@/features/activity/ActivityRows'
import { activityItemKey, flattenActivityPages } from '@/features/activity/activityItems'
import { ContactNotFound, ContactNotFoundMessage } from './ContactNotFound'
import { parseIdParam } from '@/lib/parseIdParam'

export function ContactPage() {
  const userId = parseIdParam(useParams().userId)
  const { key } = useLocation()

  return userId === null ? <ContactNotFound /> : <ContactView key={key} userId={userId} />
}

function ContactView({ userId }: { userId: number }) {
  const { t } = useLingui()
  const contactQuery = useContact(userId)
  const contact = contactQuery.data

  return (
    <>
      <PageHeader
        title={!contactQuery.isPending && !contact ? t`Contact` : undefined}
        leading={<BackLink to="/" label={t`Back to contacts`} />}
        trailing={
          contact && (
            <Link
              to={`/contacts/${userId}/edit`}
              aria-label={t`Edit contact`}
              className={buttonClassName({
                variant: 'ghost',
                size: 'icon',
                className: '[&_svg]:size-5.5',
              })}
            >
              <Pencil aria-hidden="true" />
            </Link>
          )
        }
      />

      <div className="pb-32">
        {contactQuery.isPending ? (
          <ContactSkeleton />
        ) : contact === undefined ? (
          <LoadError
            title={t`Couldn't load contact`}
            onRetry={() => contactQuery.refetch()}
            isRetrying={contactQuery.isFetching}
          />
        ) : contact === null ? (
          <ContactNotFoundMessage />
        ) : (
          <ContactDetails contact={contact} />
        )}
      </div>

      {contact && <AddExpenseButton to={addExpenseWithPath(userId)} />}
    </>
  )
}

function ContactDetails({ contact }: { contact: ContactListItem }) {
  const activityQuery = useActivity(contact.person.id)
  const sharedActivity: SharedActivity = activityQuery.isPending
    ? 'loading'
    : activityQuery.data === undefined
      ? 'failed'
      : flattenActivityPages(activityQuery.data.pages).length > 0
        ? 'some'
        : 'none'

  return (
    <>
      <ContactHeader contact={contact} sharedActivity={sharedActivity} />
      <ContactActivity contact={contact} activityQuery={activityQuery} />
    </>
  )
}

/** Whether there is any activity with the contact, which tells settled up from never shared. */
type SharedActivity = 'loading' | 'failed' | 'none' | 'some'

type ContactHeaderProps = {
  contact: ContactListItem
  sharedActivity: SharedActivity
}

function ContactHeader({ contact, sharedActivity }: ContactHeaderProps) {
  const { person } = contact
  const secondaryLine = contactSecondaryLine(contact)

  return (
    <section aria-labelledby="contact-name" className="flex flex-col gap-4 border-b px-4 py-5">
      <div className="flex min-w-0 items-center gap-3">
        <PersonAvatar id={person.id} name={person.displayName} />
        <div className="flex min-w-0 flex-1 flex-col items-start gap-0.5">
          <h1 id="contact-name" className="max-w-full truncate text-xl font-semibold">
            {person.displayName}
          </h1>
          {secondaryLine !== '' && (
            <p className="max-w-full truncate text-[13px] text-muted-foreground">{secondaryLine}</p>
          )}
          {!contact.isRegistered && (
            <span className="mt-0.5 rounded-full bg-muted px-2.5 py-0.5 text-xs text-foreground/80">
              <Trans>Not on Settle yet</Trans>
            </span>
          )}
        </div>
      </div>
      <ContactBalance contact={contact} sharedActivity={sharedActivity} />
    </section>
  )
}

function ContactBalance({ contact, sharedActivity }: ContactHeaderProps) {
  const { t } = useLingui()
  const name = getShortName(contact.person.displayName)
  const balance = findPlnAmount(contact.balances)

  if (balance !== null) {
    const direction = balanceDirection(balance)
    const youOwe = direction === 'owe'
    return (
      <div className="flex items-end justify-between gap-3">
        <p className="flex min-w-0 flex-col gap-0.5">
          <span className="truncate text-sm text-foreground/80">
            {youOwe ? t`You owe ${name}` : t`${name} owes you`}
          </span>
          <span
            className={cn(
              'text-[28px] leading-tight font-semibold whitespace-nowrap tabular-nums',
              balanceTextClassName[direction],
            )}
          >
            {formatPln(balance)}
          </span>
        </p>
        <Link
          to={settleUpPath(contact.person.id, balance)}
          className="inline-flex h-11 shrink-0 items-center rounded-full bg-primary px-5 text-[15px] font-semibold text-primary-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none active:bg-primary/85"
        >
          <Trans>Settle up</Trans>
        </Link>
      </div>
    )
  }

  // The view shows PLN only for now, so a balance in another currency must not read as settled.
  if (contact.balances.length > 0) {
    return (
      <p className="text-[15px] text-muted-foreground">
        <Trans>No PLN balance</Trans>
      </p>
    )
  }
  if (sharedActivity === 'loading') {
    return null
  }
  if (sharedActivity === 'failed') {
    return (
      <p className="text-[15px] text-muted-foreground">
        <Trans>No balance</Trans>
      </p>
    )
  }
  if (sharedActivity === 'none') {
    return (
      <p className="text-[15px] text-muted-foreground">
        <Trans>No shared expenses yet</Trans>
      </p>
    )
  }
  return (
    <p className="flex items-center gap-2 text-[15px] text-foreground/80">
      <CircleCheck className="size-5 shrink-0 text-positive" aria-hidden="true" />
      <Trans>You and {name} are settled up</Trans>
    </p>
  )
}

// History entries with settled history shown, so going back to one finds it as it was left; a new
// visit starts collapsed. Module scope, like the shell's scroll positions, outlives the page.
const expandedEntries = new Set<string>()

function useSettledHistoryToggle() {
  const { key } = useLocation()
  const [isExpanded, setExpanded] = useState(() => expandedEntries.has(key))

  const toggle = () => {
    if (isExpanded) {
      expandedEntries.delete(key)
    } else {
      expandedEntries.add(key)
    }
    setExpanded(!isExpanded)
  }

  return { isExpanded, toggle }
}

type ContactActivityProps = {
  contact: ContactListItem
  activityQuery: ReturnType<typeof useActivity>
}

function ContactActivity({ contact, activityQuery }: ContactActivityProps) {
  const { t } = useLingui()
  const { data: me } = useMe()
  const { isExpanded, toggle } = useSettledHistoryToggle()
  const name = getShortName(contact.person.displayName)

  if (activityQuery.isPending) {
    return <ActivityRowsSkeleton />
  }
  if (activityQuery.data === undefined) {
    return (
      <LoadError
        compact
        title={t`Couldn't load activity`}
        onRetry={() => activityQuery.refetch()}
        isRetrying={activityQuery.isFetching}
      />
    )
  }

  const items = flattenActivityPages(activityQuery.data.pages)
  // Rows drop the year within the current one; following the last fetch relabels them on refetch.
  const now = new Date(activityQuery.dataUpdatedAt)
  if (items.length === 0) {
    return (
      <StateMessage
        compact
        icon={<Activity className="size-7.5" aria-hidden="true" />}
        title={t`No expenses with ${name}`}
        description={
          contact.isRegistered
            ? t`Expenses and payments with ${name} show up here.`
            : t`Expenses you split with ${name} show up here. When ${name} signs up with this email, they'll see them too.`
        }
      />
    )
  }

  const firstSettled = items.findIndex((item) => item.settled)
  const openItems = firstSettled === -1 ? items : items.slice(0, firstSettled)
  const settledItems = firstSettled === -1 ? [] : items.slice(firstSettled)
  const renderRows = (rows: ActivityItem[]) => (
    <ul>
      {rows.map((item) => (
        <li key={activityItemKey(item)}>
          <ActivityRow item={item} viewerId={me?.id ?? 0} lead="category" showDate now={now} />
        </li>
      ))}
    </ul>
  )

  return (
    <section aria-label={t`Activity with ${name}`}>
      {openItems.length > 0 && renderRows(openItems)}
      {settledItems.length > 0 && (
        <SettledHistoryToggle
          settledThrough={formatShortDate(settledItems[0].occurredOn, now)}
          isExpanded={isExpanded}
          onToggle={toggle}
          hasOpenItems={openItems.length > 0}
        />
      )}
      {settledItems.length > 0 && isExpanded && renderRows(settledItems)}
      {(settledItems.length === 0 || isExpanded) && <ActivityListFooter query={activityQuery} />}
    </section>
  )
}

type SettledHistoryToggleProps = {
  settledThrough: string
  isExpanded: boolean
  onToggle: () => void
  hasOpenItems: boolean
}

/** Sits where settled history begins. One button for both states, so it keeps focus when pressed. */
function SettledHistoryToggle({
  settledThrough,
  isExpanded,
  onToggle,
  hasOpenItems,
}: SettledHistoryToggleProps) {
  const { t } = useLingui()

  return (
    <div
      className={cn(
        'flex items-center gap-3',
        isExpanded ? 'mx-4 justify-between pt-3 pb-1' : 'flex-col px-4 pt-6',
        isExpanded && hasOpenItems && 'mt-3 border-t',
      )}
    >
      {isExpanded ? (
        <h2 className="text-[13px] font-semibold tracking-wide text-muted-foreground uppercase">
          <Trans>Settled up</Trans>
        </h2>
      ) : (
        <p className="text-sm text-muted-foreground">
          <Trans>Settled up through {settledThrough}.</Trans>
        </p>
      )}
      <Button
        variant="outline"
        size="pill"
        onClick={onToggle}
        aria-label={isExpanded ? t`Hide settled history` : undefined}
      >
        {isExpanded ? <Trans>Hide</Trans> : <Trans>Show settled history</Trans>}
      </Button>
    </div>
  )
}

const skeletonRows = [
  ['48%', '40%'],
  ['62%', '46%'],
  ['40%', '52%'],
  ['56%', '38%'],
  ['44%', '48%'],
]

function ContactSkeleton() {
  return (
    <div role="status">
      <span className="sr-only">
        <Trans>Loading contact</Trans>
      </span>
      <div className="flex flex-col gap-4 border-b px-4 py-5">
        <div className="flex items-center gap-3">
          <Skeleton className="size-11 shrink-0 rounded-full" />
          <div className="flex flex-1 flex-col gap-2">
            <Skeleton className="h-4.5 w-40 rounded-md" />
            <Skeleton className="h-3 w-52" />
          </div>
        </div>
        <div className="flex items-end justify-between">
          <div className="flex flex-col gap-2">
            <Skeleton className="h-3 w-24" />
            <Skeleton className="h-7 w-36 rounded-md" />
          </div>
          <Skeleton className="h-11 w-28 rounded-full" />
        </div>
      </div>
      <SkeletonRows />
    </div>
  )
}

function ActivityRowsSkeleton() {
  return (
    <div role="status">
      <span className="sr-only">
        <Trans>Loading activity</Trans>
      </span>
      <SkeletonRows />
    </div>
  )
}

function SkeletonRows() {
  return (
    <div className="pt-2">
      {skeletonRows.map(([titleWidth, sublineWidth]) => (
        <ActivityRowSkeleton
          key={titleWidth}
          titleWidth={titleWidth}
          sublineWidth={sublineWidth}
          lead="category"
        />
      ))}
    </div>
  )
}
