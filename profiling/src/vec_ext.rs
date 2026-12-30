// Copyright 2025-Present Datadog, Inc. https://www.datadoghq.com/
// SPDX-License-Identifier: Apache-2.0 OR BSD-3-Clause

use std::collections::TryReserveError;
use std::ptr;

mod sealed {
    pub trait Sealed {}

    impl<T> Sealed for Vec<T> {}
}

pub trait VecExt<T>: sealed::Sealed {
    fn try_push(&mut self, val: T) -> Result<(), TryReserveError>;
}

impl<T> VecExt<T> for Vec<T> {
    /// Use [Vec::try_reserve] to reserve space for the additional item, and
    /// then write the item in the new slot. This is similar to [Vec::push]
    /// except it will fail if the collection cannot grow rather than panic.
    fn try_push(&mut self, value: T) -> Result<(), TryReserveError> {
        let len = self.len();
        self.try_reserve(1)?;
        // SAFETY: try_reserve ensures there is at least one item of capacity.
        let end = unsafe { self.as_mut_ptr().add(len) };
        // SAFETY: ensured by the Vec's own invariants, and that we are
        // writing into an initialized slot.
        unsafe { ptr::write(end, value) };
        // SAFETY: the len is less than or equal to the capacity due to the
        // try_reserve, and we initialized the new slot with the ptr::write.
        unsafe { self.set_len(len + 1) };
        Ok(())
    }
}

#[cfg(kani)]
mod verification {
    use super::*;

    fn assert_try_push(mut vec: Vec<u32>, expected_before: &[u32], new_val: u32) {
        let len_before = expected_before.len();
        assert_eq!(vec.len(), len_before);

        match vec.try_push(new_val) {
            Ok(()) => {
                assert_eq!(vec.len(), len_before + 1);
                assert!(vec.capacity() >= vec.len());
                assert_eq!(vec[len_before], new_val);
                for i in 0..len_before {
                    assert_eq!(vec[i], expected_before[i]);
                }
            }
            Err(_) => {
                assert_eq!(vec.len(), len_before);
                for i in 0..len_before {
                    assert_eq!(vec[i], expected_before[i]);
                }
            }
        }
    }

    #[kani::proof]
    #[kani::unwind(6)]
    fn verify_try_push_with_spare_capacity() {
        let initial: [u32; 4] = kani::any();
        let initial_len: usize = kani::any();
        kani::assume(initial_len < initial.len());

        // Single constant-size allocation with guaranteed spare capacity.
        let mut vec = Vec::from(initial);
        vec.truncate(initial_len);

        assert_try_push(vec, &initial[..initial_len], kani::any());
    }

    #[kani::proof]
    #[kani::unwind(6)]
    fn verify_try_push_from_full_vec() {
        let initial: [u32; 4] = kani::any();
        let new_val: u32 = kani::any();

        // Cover empty (0 -> alloc) and full-capacity (len == cap -> realloc) paths
        // without a symbolic-length push loop that multiplies realloc states.
        let case: u8 = kani::any();
        kani::assume(case <= 4);
        match case {
            0 => assert_try_push(Vec::new(), &[], new_val),
            1 => assert_try_push(Vec::from([initial[0]]), &initial[..1], new_val),
            2 => assert_try_push(Vec::from([initial[0], initial[1]]), &initial[..2], new_val),
            3 => assert_try_push(
                Vec::from([initial[0], initial[1], initial[2]]),
                &initial[..3],
                new_val,
            ),
            _ => assert_try_push(Vec::from(initial), &initial, new_val),
        }
    }

    #[kani::proof]
    fn verify_try_push_zst() {
        let initial_len: usize = kani::any();
        let mut vec = vec![(); initial_len];

        match vec.try_push(()) {
            Ok(()) => {
                assert!(initial_len < usize::MAX);
                assert_eq!(vec.len(), initial_len + 1);
            }
            Err(_) => {
                assert_eq!(initial_len, usize::MAX);
                assert_eq!(vec.len(), initial_len);
            }
        }
    }
}
