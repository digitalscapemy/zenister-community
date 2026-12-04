import { Form, Head, setLayoutProps } from '@inertiajs/react';
import { REGEXP_ONLY_DIGITS } from 'input-otp';
import { motion } from 'motion/react';
import { useMemo, useState } from 'react';
import {
    InputOTP,
    InputOTPGroup,
    InputOTPSlot,
} from '@/components/ui/input-otp';
import {
    FieldError,
    PillButton,
    ZenInput,
    focusRing,
} from '@/components/zen/form';
import { OTP_MAX_LENGTH } from '@/hooks/use-two-factor-auth';
import { fadeUp } from '@/lib/motion';
import { store } from '@/routes/two-factor/login';

export default function TwoFactorChallenge() {
    const [showRecoveryInput, setShowRecoveryInput] = useState<boolean>(false);
    const [code, setCode] = useState<string>('');

    const authConfigContent = useMemo<{
        title: string;
        accent: string;
        description: string;
        toggleText: string;
    }>(() => {
        if (showRecoveryInput) {
            return {
                title: 'Use a',
                accent: 'recovery code',
                description:
                    'Confirm access to your account by entering one of your emergency recovery codes.',
                toggleText: 'log in with an authentication code',
            };
        }

        return {
            title: 'Enter your',
            accent: 'code',
            description:
                'Enter the authentication code provided by your authenticator application.',
            toggleText: 'log in with a recovery code',
        };
    }, [showRecoveryInput]);

    setLayoutProps({
        title: authConfigContent.title,
        accent: authConfigContent.accent,
        description: authConfigContent.description,
    });

    const toggleRecoveryMode = (clearErrors: () => void): void => {
        setShowRecoveryInput(!showRecoveryInput);
        clearErrors();
        setCode('');
    };

    return (
        <>
            <Head title="Two-factor authentication" />

            <Form
                {...store.form()}
                className="flex flex-col gap-5"
                resetOnError
                resetOnSuccess={!showRecoveryInput}
            >
                {({ errors, processing, clearErrors }) => (
                    <>
                        {showRecoveryInput ? (
                            <motion.div
                                key="recovery"
                                variants={fadeUp}
                                className="grid gap-2"
                            >
                                <ZenInput
                                    name="recovery_code"
                                    type="text"
                                    aria-label="Recovery code"
                                    placeholder="Enter recovery code"
                                    autoFocus={showRecoveryInput}
                                    required
                                    aria-invalid={!!errors.recovery_code}
                                />
                                <FieldError message={errors.recovery_code} />
                            </motion.div>
                        ) : (
                            <motion.div
                                key="code"
                                variants={fadeUp}
                                className="flex flex-col items-center gap-3 text-center"
                            >
                                <InputOTP
                                    name="code"
                                    aria-label="Authentication code"
                                    maxLength={OTP_MAX_LENGTH}
                                    value={code}
                                    onChange={(value) => setCode(value)}
                                    disabled={processing}
                                    pattern={REGEXP_ONLY_DIGITS}
                                    autoFocus
                                >
                                    <InputOTPGroup className="gap-1.5 sm:gap-2">
                                        {Array.from(
                                            { length: OTP_MAX_LENGTH },
                                            (_, index) => (
                                                <InputOTPSlot
                                                    key={index}
                                                    index={index}
                                                    className="h-14 w-10 rounded-2xl border border-white/10 bg-panel-2 font-mono text-xl shadow-none first:rounded-l-2xl last:rounded-r-2xl sm:w-12"
                                                />
                                            ),
                                        )}
                                    </InputOTPGroup>
                                </InputOTP>
                                <FieldError message={errors.code} />
                            </motion.div>
                        )}

                        <motion.div variants={fadeUp}>
                            <PillButton type="submit" disabled={processing}>
                                Continue
                            </PillButton>
                        </motion.div>

                        <motion.div
                            variants={fadeUp}
                            className="text-center text-[15px] text-muted-foreground"
                        >
                            <span>or you can </span>
                            <button
                                type="button"
                                className={`cursor-pointer text-foreground underline decoration-neutral-500 underline-offset-4 transition-colors duration-300 ease-out hover:decoration-current! ${focusRing}`}
                                onClick={() => toggleRecoveryMode(clearErrors)}
                            >
                                {authConfigContent.toggleText}
                            </button>
                        </motion.div>
                    </>
                )}
            </Form>
        </>
    );
}
