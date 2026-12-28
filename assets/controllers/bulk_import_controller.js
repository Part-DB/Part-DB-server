import { Controller } from "@hotwired/stimulus"
import { trans } from "../translator"

/** The message which should be shown after the page was reloaded is stored here */
const MESSAGE_STORAGE_KEY = 'bulkImportMessage'

export default class extends Controller {
    static targets = ["progressBar", "progressText"]
    static values = {
        csrfToken: String,
        jobId: Number,
        partId: Number,
        researchUrl: String,
        researchAllUrl: String,
        markCompletedUrl: String,
        markSkippedUrl: String,
        markPendingUrl: String,
        quickApplyUrl: String,
        quickApplyAllUrl: String
    }

    connect() {
        // Auto-refresh progress if job is in progress
        if (this.hasProgressBarTarget) {
            this.startProgressUpdates()
        }
        
        // Restore scroll position after page reload (if any)
        this.restoreScrollPosition()
        this.showStoredMessage()
    }

    getHeaders() {
        const headers = {
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-Token': this.csrfTokenValue
        }

        return headers
    }

    async fetchWithErrorHandling(url, options = {}, timeout = 30000) {
        const controller = new AbortController()
        const timeoutId = setTimeout(() => controller.abort(), timeout)
        
        try {
            const response = await fetch(url, {
                ...options,
                headers: { ...this.getHeaders(), ...options.headers },
                signal: controller.signal
            })

            clearTimeout(timeoutId)

            if (!response.ok) {
                // Our own errors are JSON, everything else (e.g. an error page) is not useful for the user
                const data = await response.json().catch(() => null)
                throw new Error(data?.error || trans('bulk_import.error.server', {'%status%': response.status}))
            }

            return await response.json()
        } catch (error) {
            clearTimeout(timeoutId)

            if (error.name === 'AbortError') {
                throw new Error(trans('bulk_import.error.timeout'), { cause: error })
            } else if (error instanceof TypeError) { // Thrown by fetch(), if the server could not be reached
                throw new Error(trans('error_handler.network_error.message'), { cause: error })
            } else {
                throw error
            }
        }
    }

    disconnect() {
        if (this.progressInterval) {
            clearInterval(this.progressInterval)
        }
    }

    startProgressUpdates() {
        // Progress updates are handled via page reload for better reliability
        // No need for periodic updates since state changes trigger page refresh
    }

    restoreScrollPosition() {
        const savedPosition = sessionStorage.getItem('bulkImportScrollPosition')
        if (savedPosition) {
            // Restore scroll position after a small delay to ensure page is fully loaded
            setTimeout(() => {
                window.scrollTo(0, parseInt(savedPosition))
                // Clear the saved position so it doesn't interfere with normal navigation
                sessionStorage.removeItem('bulkImportScrollPosition')
            }, 100)
        }
    }

    async markCompleted(event) {
        const partId = event.currentTarget.dataset.partId
        
        try {
            const url = this.markCompletedUrlValue.replace('__PART_ID__', partId)
            const data = await this.fetchWithErrorHandling(url, { method: 'POST' })
            
            if (data.success) {
                this.updateProgressDisplay(data)
                this.markRowAsCompleted(partId)
            } else {
                this.showErrorMessage(data.error || trans('bulk_import.error.mark'))
            }
        } catch (error) {
            console.error('Error marking part as completed:', error)
            this.showErrorMessage(error.message || trans('bulk_import.error.mark'))
        }
    }

    async markSkipped(event) {
        const partId = event.currentTarget.dataset.partId

        try {
            const url = this.markSkippedUrlValue.replace('__PART_ID__', partId)
            const data = await this.fetchWithErrorHandling(url, {
                method: 'POST'
            })
            
            if (data.success) {
                this.updateProgressDisplay(data)
                this.markRowAsSkipped(partId)
            } else {
                this.showErrorMessage(data.error || trans('bulk_import.error.mark'))
            }
        } catch (error) {
            console.error('Error marking part as skipped:', error)
            this.showErrorMessage(error.message || trans('bulk_import.error.mark'))
        }
    }

    async markPending(event) {
        const partId = event.currentTarget.dataset.partId
        
        try {
            const url = this.markPendingUrlValue.replace('__PART_ID__', partId)
            const data = await this.fetchWithErrorHandling(url, { method: 'POST' })
            
            if (data.success) {
                this.updateProgressDisplay(data)
                this.markRowAsPending(partId)
            } else {
                this.showErrorMessage(data.error || trans('bulk_import.error.mark'))
            }
        } catch (error) {
            console.error('Error marking part as pending:', error)
            this.showErrorMessage(error.message || trans('bulk_import.error.mark'))
        }
    }

    updateProgressDisplay(data) {
        if (this.hasProgressBarTarget) {
            this.progressBarTarget.style.width = `${data.progress}%`
            this.progressBarTarget.setAttribute('aria-valuenow', data.progress)
        }
        
        if (this.hasProgressTextTarget) {
            this.progressTextTarget.textContent = trans('bulk_import.progress', {'%completed%': data.completed_count, '%total%': data.total_count})
        }
    }

    markRowAsCompleted(partId) {
        // Save scroll position and refresh page to show updated state
        sessionStorage.setItem('bulkImportScrollPosition', window.scrollY.toString())
        window.location.reload()
    }

    markRowAsSkipped(partId) {
        // Save scroll position and refresh page to show updated state
        sessionStorage.setItem('bulkImportScrollPosition', window.scrollY.toString())
        window.location.reload()
    }

    markRowAsPending(partId) {
        // Save scroll position and refresh page to show updated state
        sessionStorage.setItem('bulkImportScrollPosition', window.scrollY.toString())
        window.location.reload()
    }

    async researchPart(event) {
        event.preventDefault()
        event.stopPropagation()
        
        const partId = event.currentTarget.dataset.partId
        const spinner = event.currentTarget.querySelector(`[data-research-spinner="${partId}"]`)
        const button = event.currentTarget
        
        // Show loading state
        if (spinner) {
            spinner.style.display = 'inline-block'
        }
        button.disabled = true
        
        try {
            const url = this.researchUrlValue.replace('__PART_ID__', partId)
            const data = await this.fetchWithErrorHandling(url, { method: 'POST' })

            if (data.success) {
                this.reloadWithMessage('success', trans('bulk_import.research.success', {'%count%': data.results_count}))
            } else {
                this.showErrorMessage(data.error || trans('bulk_import.error.research'))
            }
        } catch (error) {
            console.error('Error researching part:', error)
            this.showErrorMessage(error.message || trans('bulk_import.error.research'))
        } finally {
            // Hide loading state
            if (spinner) {
                spinner.style.display = 'none'
            }
            button.disabled = false
        }
    }

    async researchAllParts(event) {
        event.preventDefault()
        event.stopPropagation()
        
        const spinner = document.getElementById('research-all-spinner')
        const button = event.currentTarget
        
        // Show loading state
        if (spinner) {
            spinner.style.display = 'inline-block'
        }
        button.disabled = true
        
        try {
            // 2 minute timeout for bulk operations
            const data = await this.fetchWithErrorHandling(this.researchAllUrlValue, { method: 'POST' }, 120000)

            if (data.success) {
                this.reloadWithMessage('success', trans('bulk_import.research_all.success', {'%count%': data.researched_count}))
            } else {
                this.showErrorMessage(data.error || trans('bulk_import.error.research'))
            }
        } catch (error) {
            console.error('Error researching all parts:', error)
            this.showErrorMessage(error.message || trans('bulk_import.error.research'))
        } finally {
            // Hide loading state
            if (spinner) {
                spinner.style.display = 'none'
            }
            button.disabled = false
        }
    }

    async quickApply(event) {
        event.preventDefault()
        event.stopPropagation()

        const partId = event.currentTarget.dataset.partId
        const providerKey = event.currentTarget.dataset.providerKey
        const providerId = event.currentTarget.dataset.providerId
        const button = event.currentTarget
        const originalHtml = button.innerHTML

        button.disabled = true
        button.innerHTML = '<span class="spinner-border spinner-border-sm"></span> ' + trans('bulk_import.quick_apply.applying')

        try {
            const url = this.quickApplyUrlValue.replace('__PART_ID__', partId)
            const data = await this.fetchWithErrorHandling(url, {
                method: 'POST',
                body: JSON.stringify({ providerKey, providerId })
            }, 60000)

            if (data.success) {
                this.updateProgressDisplay(data)
                this.reloadWithMessage('success', data.message)
            } else {
                this.showErrorMessage(data.error || trans('bulk_import.error.quick_apply'))
                button.innerHTML = originalHtml
                button.disabled = false
            }
        } catch (error) {
            console.error('Error in quick apply:', error)
            this.showErrorMessage(error.message || trans('bulk_import.error.quick_apply'))
            button.innerHTML = originalHtml
            button.disabled = false
        }
    }

    async quickApplyAll(event) {
        event.preventDefault()
        event.stopPropagation()

        if (!confirm(trans('bulk_import.quick_apply_all.confirm'))) {
            return
        }

        const button = event.currentTarget
        const spinner = document.getElementById('quick-apply-all-spinner')
        const originalHtml = button.innerHTML

        button.disabled = true
        if (spinner) {
            spinner.style.display = 'inline-block'
        }

        try {
            const data = await this.fetchWithErrorHandling(this.quickApplyAllUrlValue, {
                method: 'POST'
            }, 300000)

            if (data.success) {
                this.updateProgressDisplay(data)

                const message = trans('bulk_import.quick_apply_all.result', {
                    '%applied%': data.applied ?? 0,
                    '%failed%': data.failed ?? 0,
                    '%no_results%': data.no_results ?? 0,
                })
                const errors = data.errors ?? []
                this.reloadWithMessage(errors.length > 0 ? 'error' : 'success', [message, ...errors].join('\n'))
            } else {
                this.showErrorMessage(data.error || trans('bulk_import.error.quick_apply'))
                button.innerHTML = originalHtml
                button.disabled = false
            }
        } catch (error) {
            console.error('Error in quick apply all:', error)
            this.showErrorMessage(error.message || trans('bulk_import.error.quick_apply'))
            button.innerHTML = originalHtml
            button.disabled = false
        } finally {
            if (spinner) {
                spinner.style.display = 'none'
            }
        }
    }

    /**
     * Reload the page and show the message afterwards, as it would disappear before anybody can read it otherwise.
     */
    reloadWithMessage(type, message) {
        sessionStorage.setItem('bulkImportScrollPosition', window.scrollY.toString())
        if (message) {
            sessionStorage.setItem(MESSAGE_STORAGE_KEY, JSON.stringify({type, message}))
        }
        window.location.reload()
    }

    showStoredMessage() {
        const stored = sessionStorage.getItem(MESSAGE_STORAGE_KEY)
        if (stored) {
            sessionStorage.removeItem(MESSAGE_STORAGE_KEY)
            const {type, message} = JSON.parse(stored)
            this.showToast(type, message)
        }
    }

    showErrorMessage(message) {
        this.showToast('error', message)
    }

    showToast(type, message) {
        // Create a simple alert that doesn't disrupt layout
        const alertId = 'alert-' + Date.now()
        const iconClass = type === 'success' ? 'fa-check-circle' : 'fa-exclamation-triangle'
        const alertClass = type === 'success' ? 'alert-success' : 'alert-danger'
        
        const alertHTML = `
            <div class="alert ${alertClass} alert-dismissible fade show position-fixed" 
                 style="top: 20px; right: 20px; z-index: 9999; max-width: 400px; max-height: 80vh; overflow-y: auto; white-space: pre-line;" 
                 id="${alertId}"><i class="fas ${iconClass} me-2"></i><span data-toast-message></span><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>
        `
        
        // Add alert to body
        document.body.insertAdjacentHTML('beforeend', alertHTML)
        // The message can contain user content (e.g. part names), so it must be inserted as text and not as HTML
        document.getElementById(alertId).querySelector('[data-toast-message]').textContent = message
        
        // Errors stay until they are closed, so there is enough time to read them
        if (type === 'error') {
            return
        }

        // Auto-remove after 5 seconds
        setTimeout(() => {
            const alertElement = document.getElementById(alertId)
            if (alertElement) {
                alertElement.remove()
            }
        }, 5000)
    }
}